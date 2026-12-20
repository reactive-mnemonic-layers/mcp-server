<?php

namespace Alcedo\Rml\McpServer\Tests\Validator;

use Alcedo\Rml\McpServer\Exception\InvalidSchemaException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Validator\JsonSchema\LimitExceededException;
use Alcedo\Rml\McpServer\Validator\JsonSchema\PatternMatcher;
use Alcedo\Rml\McpServer\Validator\JsonSchema\ValidationLimits;
use Alcedo\Rml\McpServer\Validator\SchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Validates values against the parts of JSON Schema 2020-12 and draft-07 that MCP relies on.
 * Each value and schema is the one of a property "v".
 */
class JsonSchemaTest extends TestCase
{
    private const array TREE = [
        'type' => 'object',
        'properties' => ['children' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/tree']]],
        'additionalProperties' => false,
    ];

    /**
     * @return array<string, array{array, mixed, mixed}> A schema, a value that satisfies it and
     *                                                   one that does not.
     */
    public static function keywords(): array
    {
        $string = ['type' => 'string'];
        $integer = ['type' => 'integer'];

        return [
            '$ref' => [['$ref' => '#/$defs/name'], 'a', 1],
            'recursive $ref' => [['$ref' => '#/$defs/tree'], ['children' => [['children' => []]]], ['children' => [['x' => 1]]]],
            'keywords next to $ref' => [['$ref' => '#/$defs/name', 'maxLength' => 1], 'a', 'ab'],
            'anyOf' => [['anyOf' => [$string, $integer]], 1, true],
            'oneOf' => [['oneOf' => [$integer, ['type' => 'number', 'minimum' => 5]]], 1, 6],
            'allOf' => [['allOf' => [$string, ['minLength' => 2]]], 'ab', 'a'],
            'not' => [['not' => $string], 1, 'a'],
            'if, then, else' => [['if' => $string, 'then' => ['minLength' => 2], 'else' => $integer], 'ab', 'a'],
            'const' => [['const' => 'a'], 'a', 'b'],
            'const null' => [['const' => null], null, 0],
            'enum' => [['enum' => ['a', 1]], 1, '1'],
            'exclusiveMinimum' => [['exclusiveMinimum' => 1], 2, 1],
            'exclusiveMaximum' => [['exclusiveMaximum' => 1], 0, 1],
            'large integers' => [['maximum' => 9007199254740992], 9007199254740992, 9007199254740993],
            'large exclusive integers' => [['exclusiveMinimum' => 9007199254740992], 9007199254740993, 9007199254740992],
            'false in allOf' => [['anyOf' => [['type' => 'string'], ['allOf' => [true, false]]]], 'a', 1],
            'true in oneOf' => [['oneOf' => [true, ['type' => 'string'], false]], 1, 'a'],
            'only true in oneOf' => [['anyOf' => [['type' => 'string'], ['oneOf' => [true, true]]]], 'a', 1],
            'ids in plain values' => [
                [
                    'examples' => [['$id' => 'x'], ['$id' => 'x']],
                    'default' => ['$id' => 'x'],
                    'enum' => [['$id' => 'x'], ['$id' => 'x', 'a' => 1]],
                ],
                ['$id' => 'x'],
                ['$id' => 'y'],
            ],
            'multipleOf' => [['multipleOf' => 0.01], 19.99, 19.999],
            'multipleOf with an amount' => [['multipleOf' => 0.01], 100.1, 100.101],
            'multipleOf with a large amount' => [['multipleOf' => 0.01], 1234567.89, 1234567.895],
            'multipleOf with a rounding error' => [['multipleOf' => 0.1], 0.1 + 0.2, 0.31],
            'multipleOf beyond 15 digits' => [['multipleOf' => 1], 1000000000000000.0, 1000000000000000.5],
            'multipleOf near the precision of the value' => [['multipleOf' => 0.01], 10000000000000.0, 10000000000000.001],
            'multipleOf beyond 64 bits' => [['multipleOf' => 1024], 2.0 ** 70, 1025.0],
            'multipleOf with exponents' => [['multipleOf' => 1.0e-7], 3.0e-7, 2.5e-7],
            'multipleOf with an integer' => [['multipleOf' => 3], 9007199254740993, 9007199254740992],
            'uniqueItems' => [['uniqueItems' => true], [1, '1', true], [1, 2, 1.0]],
            'uniqueItems with objects' => [
                ['uniqueItems' => true],
                [['a' => 1], ['a' => 2]],
                [['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]],
            ],
            'additionalProperties' => [
                ['type' => 'object', 'properties' => ['a' => $string], 'additionalProperties' => $integer],
                ['a' => 'x', 'b' => 1],
                ['a' => 'x', 'b' => 'y'],
            ],
            'unevaluatedProperties' => [
                ['allOf' => [['properties' => ['a' => $string]]], 'unevaluatedProperties' => false],
                ['a' => 'x'],
                ['a' => 'x', 'b' => 1],
            ],
            'unevaluatedProperties next to a nested object' => [
                ['properties' => ['a' => ['properties' => ['b' => true]]], 'unevaluatedProperties' => false],
                ['a' => ['b' => 1]],
                ['a' => ['b' => 1], 'b' => 2],
            ],
            'unevaluatedProperties with alternatives' => [
                [
                    'anyOf' => [
                        ['properties' => ['a' => $string], 'required' => ['a']],
                        ['properties' => ['b' => $string], 'required' => ['b']],
                    ],
                    'unevaluatedProperties' => $integer,
                ],
                ['a' => 'x', 'b' => 1],
                ['a' => 'x', 'c' => 'y'],
            ],
            'unevaluatedItems' => [['prefixItems' => [true], 'unevaluatedItems' => false], [1], [1, 2]],
            'unevaluatedItems with contains' => [
                ['contains' => $string, 'unevaluatedItems' => $integer], ['a', 1, 'b'], ['a', null],
            ],
            'patternProperties' => [['patternProperties' => ['^n_' => $integer]], ['n_a' => 1], ['n_a' => 'x']],
            'propertyNames' => [['propertyNames' => ['maxLength' => 1]], ['a' => 1], ['ab' => 1]],
            'dependentRequired' => [['dependentRequired' => ['a' => ['b']]], ['a' => 1, 'b' => 1], ['a' => 1]],
            'prefixItems' => [['prefixItems' => [$string, $integer], 'items' => false], ['a', 1], ['a', 1, 2]],
            'contains' => [['contains' => $integer], ['a', 1], ['a']],
            'minLength without type' => [['minLength' => 2], 1, 'a'],
            'minLength with a list of types' => [['type' => ['string', 'null'], 'minLength' => 2], null, 'a'],
            '1.0 is an integer' => [$integer, 1.0, 1.5],
            'characters are counted, not bytes' => [['maxLength' => 2], 'éé', 'ééé'],
            'decimal limits' => [['maxItems' => 2.0], [1, 2], [1, 2, 3]],
            'boolean schemas' => [['properties' => ['a' => true, 'b' => false]], ['a' => 1], ['b' => 1]],
            'empty schemas' => [['properties' => ['a' => []], 'items' => [], 'minProperties' => 1], ['a' => 1], (object) []],
            'reference with braces' => [
                ['$id' => 'https://example.com/b', '$ref' => '#/$defs/{x}', '$defs' => ['{x}' => $integer]], 1, 'a',
            ],
            'reference inside a schema with an id' => [
                ['$id' => 'https://example.com/a', '$ref' => '#/x/y', 'x' => ['y' => ['enum' => ['a']]]], 'a', 'b',
            ],
            'list rules in a branch' => [['if' => ['type' => 'array'], 'then' => ['maxItems' => 1]], [1], [1, 2]],
            'contentSchema' => [['type' => 'string', 'contentSchema' => ['$ref' => 'https://example.com/x']], '{}', 1],
            'numeric names in a branch' => [
                [
                    'if' => ['type' => 'string'],
                    'else' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                ],
                ['a'],
                [1],
            ],
            'numeric names next to not' => [['not' => ['required' => ['bad']]], ['a'], ['bad' => 1]],
            'reference to an example' => [
                ['$id' => 'https://example.com/e', '$ref' => '#/examples/0', 'examples' => [$string]], 'a', 1,
            ],
            'reference to an empty schema' => [
                [
                    '$id' => 'https://example.com/f',
                    'properties' => ['a' => ['$ref' => '#/parts/x'], 'b' => ['$ref' => '#/contentSchema']],
                    'required' => ['a'],
                    'parts' => ['x' => []],
                    'contentSchema' => [],
                ],
                ['a' => 1, 'b' => 1],
                ['b' => 1],
            ],
            'requirement in a branch' => [['if' => true, 'then' => ['required' => ['a']]], ['a' => 1], []],
            'numeric property names' => [
                ['type' => 'object', 'properties' => [$string, $integer]],
                ['a', 1],
                ['a', 'b'],
            ],
        ];
    }

    #[DataProvider('keywords')]
    public function testKeyword(array $schema, mixed $valid, mixed $invalid): void
    {
        $this->validate($schema, $valid);
        $this->expectException(ValidationException::class);
        $this->validate($schema, $invalid);
    }

    /**
     * @return array<string, array{array, mixed}>
     */
    public static function emptyArrays(): array
    {
        $list = ['type' => 'array', 'minItems' => 1];

        return [
            'object' => [['type' => 'object'], []],
            'object by its keywords' => [['properties' => ['a' => true], 'maxProperties' => 0], []],
            'object behind $ref' => [['$ref' => '#/$defs/tree'], []],
            'list' => [['type' => 'array'], []],
            'one of both' => [['anyOf' => [$list, ['type' => 'object']]], []],
            'objects in a list' => [['items' => ['type' => 'object']], [[], []]],
            'object in additional properties' => [['additionalProperties' => ['type' => 'object']], ['a' => []]],
            'object in pattern properties' => [['patternProperties' => ['^a' => ['type' => 'object']]], ['a' => []]],
            'object in a tuple' => [['prefixItems' => [['type' => 'array'], ['type' => 'object']]], [[], []]],
            'object behind an anchor' => [['$ref' => '#anchor'], []],
            'neither excluded by not: list' => [['not' => ['type' => 'object']], []],
            'list that only a condition takes for an object' => [
                ['if' => ['type' => 'object'], 'then' => ['required' => ['k']], 'else' => true], [1, 2],
            ],
            'neither excluded by not: object' => [['not' => ['type' => 'array']], []],
            'empty object in enum' => [['type' => 'object', 'enum' => [[], ['a' => 1]]], []],
            'empty object in const' => [['type' => 'object', 'const' => []], []],
            'list and object side by side' => [
                ['properties' => [
                    'a' => ['anyOf' => [['type' => 'array'], ['type' => 'object', 'minProperties' => 1]]],
                    'b' => ['anyOf' => [$list, ['type' => 'object']]],
                ]],
                ['a' => [], 'b' => []],
            ],
            'a real object' => [['type' => 'object'], (object) []],
        ];
    }

    #[DataProvider('emptyArrays')]
    public function testAnEmptyArrayIsTakenForWhatTheSchemaExpects(array $schema, mixed $value): void
    {
        $this->validate($schema, $value);

        $this->addToAssertionCount(1);
    }

    public function testAnEmptyArrayIsTakenForAnObjectByTheKeywordsOfAnAlternative(): void
    {
        $this->expectException(ValidationException::class);

        $this->validate(['anyOf' => [['type' => 'string'], ['required' => ['a']]]], []);
    }

    public function testAnEmptyObjectIsFoundInsideOfDraft07Dependencies(): void
    {
        new SchemaValidator()->validateSchema(['a' => 1, 'b' => []], [
            '$schema' => 'http://json-schema.org/draft-07/schema#',
            'type' => 'object',
            'dependencies' => ['a' => ['properties' => ['b' => ['type' => 'object']]]],
        ]);

        $this->addToAssertionCount(1);
    }

    public function testADraft07IdMayNameAnAnchor(): void
    {
        $schema = [
            '$schema' => 'http://json-schema.org/draft-07/schema#',
            '$id' => '#root',
            'type' => 'object',
            'properties' => ['child' => ['$ref' => '#root'], 'n' => ['type' => 'integer']],
        ];
        new SchemaValidator()->validateSchema(['child' => ['n' => 1]], $schema);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Value at "child.n" must be of type "integer"');
        new SchemaValidator()->validateSchema(['child' => ['n' => 'x']], $schema);
    }

    public function testAReferenceMayLeadUnderAnUnknownKeyword(): void
    {
        $schema = [
            'components' => ['a' => ['type' => 'object', 'properties' => ['any' => [], 'n' => ['$ref' => '#/components/n']]], 'n' => ['type' => 'integer']],
            'properties' => ['v' => ['$ref' => '#/components/a']],
        ];
        new SchemaValidator()->validateSchema(['v' => ['any' => 1, 'n' => 1]], $schema);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Value at "v.n" must be of type "integer"');
        new SchemaValidator()->validateSchema(['v' => ['n' => 'x']], $schema);
    }

    public function testAnObjectIsNotAcceptedAsAList(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Value at "v" must be of type "array"');

        $this->validate(['type' => 'array'], (object) []);
    }

    /**
     * @return array<string, array{array, mixed, string}>
     */
    public static function messages(): array
    {
        return [
            'through a reference' => [
                ['items' => ['$ref' => '#/$defs/name']], ['a', 1], 'Value at "v.1" must be of type "string"',
            ],
            'alternatives' => [
                ['anyOf' => [['type' => 'string'], ['type' => 'null']]], 1,
                'Value at "v" must match at least one of the alternatives',
            ],
            'several alternatives at once' => [
                ['oneOf' => [['minimum' => 1], ['minimum' => 2]]], 3,
                'Value at "v" must match exactly one of the alternatives',
            ],
            'unevaluated property' => [['unevaluatedProperties' => false], ['a' => 1], 'Unexpected property "v.a"'],
            'forbidden property' => [['properties' => ['a' => false]], ['a' => 1], 'Value at "v" does not satisfy "properties"'],
            'dependent property' => [['dependentRequired' => ['a' => ['b']]], ['a' => 1], 'Missing required property "v.b"'],
            'other keyword' => [['not' => ['type' => 'string']], 'a', 'Value at "v" does not satisfy "not"'],
        ];
    }

    #[DataProvider('messages')]
    public function testTheMessageSaysWhatIsWrong(array $schema, mixed $value, string $message): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs($message);

        $this->validate($schema, $value);
    }

    public function testTheMessageIsKeptWhenTheSameSchemaIsAppliedAgain(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Missing required property "v.name"');

        $named = ['$ref' => '#/$defs/named'];
        new SchemaValidator()->validateSchema(['v' => ['x' => 1]], [
            '$defs' => ['named' => ['required' => ['name']]],
            'properties' => [
                'v' => ['type' => 'object', 'if' => $named, 'then' => ['required' => ['k']], 'else' => $named],
            ],
        ]);
    }

    public function testMultipleOfDoesNotDependOnTheConfiguredPrecision(): void
    {
        $precision = ini_set('serialize_precision', '17');
        try {
            foreach ([0.3, 0.7, 1.5] as $value) {
                $this->validate(['multipleOf' => 0.1], $value);
            }
        } finally {
            ini_set('serialize_precision', $precision);
        }

        $this->addToAssertionCount(1);
    }

    public function testFormatIsNotEnforced(): void
    {
        $this->validate(['type' => 'string', 'format' => 'email', 'contentEncoding' => 'base64'], 'not an email');

        $this->addToAssertionCount(1);
    }

    public function testDraft07HasItsOwnRules(): void
    {
        $schema = [
            '$schema' => 'http://json-schema.org/draft-07/schema#',
            'definitions' => ['name' => ['type' => 'string']],
            'properties' => [
                // Keywords next to "$ref" do not count in this dialect.
                'name' => ['$ref' => '#/definitions/name', 'maxLength' => 1],
                'pair' => ['items' => [['type' => 'string'], ['type' => 'object']], 'additionalItems' => false],
            ],
        ];
        new SchemaValidator()->validateSchema(['name' => 'abc', 'pair' => ['a', []]], $schema);

        $this->expectException(ValidationException::class);
        new SchemaValidator()->validateSchema(['pair' => ['a', [], 1]], $schema);
    }

    /**
     * @return array<string, array{array, string}> A schema that cannot be used, and why.
     */
    public static function unusable(): array
    {
        $deep = [];
        for ($i = 0; $i < 200; $i++) {
            $deep = ['items' => $deep];
        }

        return [
            'other dialect' => [
                ['$schema' => 'http://json-schema.org/draft-04/schema#'],
                'Unsupported JSON Schema dialect "http://json-schema.org/draft-04/schema#"',
            ],
            'dialect of its own' => [['$schema' => 'https://example.com/meta'], 'Unsupported JSON Schema dialect'],
            'dialect that is no string' => [['$schema' => 5], 'Unsupported JSON Schema dialect 5'],
            'other dialect inside' => [
                ['properties' => ['v' => ['$schema' => 'http://json-schema.org/draft-07/schema']]],
                'The schema mixes JSON Schema dialects',
            ],
            'dynamic reference' => [['items' => ['$dynamicRef' => '#x']], '"$dynamicRef" is not supported'],
            'dynamic reference under an unknown keyword' => [
                ['x' => ['a' => ['$dynamicRef' => '#m']], 'properties' => ['v' => ['$ref' => '#/x/a']]],
                '"$dynamicRef" is not supported',
            ],
            'network reference' => [['$ref' => 'https://example.com/schema.json'], 'Unresolved reference'],
            'file reference' => [['$ref' => 'file://' . __FILE__], 'Unresolved reference'],
            'missing target' => [['$ref' => '#/$defs/missing'], 'Unresolved reference'],
            'malformed keyword' => [['minProperties' => 'x'], 'The schema is not valid'],
            'type that is a nested list' => [['type' => [['object']]], '"type" must be a string'],
            'malformed type' => [['type' => 'text'], 'The schema is not valid'],
            'no schema where one is required' => [['properties' => ['v' => 'string']], 'is not a schema'],
            'no map where one is required' => [['properties' => 'v'], '"properties" must be an object'],
            'no list where one is required' => [['anyOf' => 'v'], '"anyOf" must be a list'],
            'nested too deeply' => [$deep, 'nested deeper than'],
        ];
    }

    #[DataProvider('unusable')]
    public function testASchemaThatCannotBeUsedIsReportedAsSuch(array $schema, string $message): void
    {
        $this->expectException(InvalidSchemaException::class);
        $this->expectExceptionMessageIsOrContains($message);

        new SchemaValidator()->validateSchema(['v' => 1], $schema);
    }

    #[DataProvider('unusable')]
    public function testASchemaThatCannotBeUsedIsFoundWithoutAValue(array $schema, string $message): void
    {
        $this->expectException(InvalidSchemaException::class);
        $this->expectExceptionMessageIsOrContains($message);

        new SchemaValidator()->assertUsable($schema);
    }

    public function testAUsableSchemaIsNotReported(): void
    {
        new SchemaValidator()->assertUsable([]);
        foreach (self::keywords() as [$schema]) {
            new SchemaValidator()->assertUsable($schema + [
                '$defs' => ['name' => ['type' => 'string'], 'tree' => self::TREE],
            ]);
        }

        $this->addToAssertionCount(1);
    }

    public function testAPropertyMayBeNamedLikeAKeyword(): void
    {
        $schema = ['properties' => ['$schema' => ['type' => 'string'], '$dynamicRef' => ['type' => 'string']]];

        new SchemaValidator()->validateSchema(['$schema' => 'x', '$dynamicRef' => 'y'], $schema);

        $this->addToAssertionCount(1);
    }

    public function testARelativeIdIsAccepted(): void
    {
        $schema = ['$id' => 'tool', '$defs' => ['a' => ['type' => 'string']], 'properties' => ['v' => ['$ref' => '#/$defs/a']]];
        new SchemaValidator()->validateSchema(['v' => 'x'], $schema);

        $this->expectException(ValidationException::class);
        new SchemaValidator()->validateSchema(['v' => 1], $schema);
    }

    /**
     * @return array<string, array{array}> Schemas that would never end, or take hours.
     */
    public static function expensive(): array
    {
        $definitions = ['d40' => true];
        for ($i = 0; $i < 40; $i++) {
            $next = ['$ref' => '#/$defs/d' . ($i + 1)];
            $definitions['d' . $i] = ['allOf' => [$next, $next]];
        }

        return [
            'reference to itself' => [['$ref' => '#']],
            'exponential' => [['properties' => ['v' => ['$ref' => '#/$defs/d0']], '$defs' => $definitions]],
        ];
    }

    #[DataProvider('expensive')]
    public function testTheWorkIsBounded(array $schema): void
    {
        // Xdebug would otherwise stop the recursion before the limit under test does.
        $nesting = ini_set('xdebug.max_nesting_level', '-1');
        try {
            new SchemaValidator()->validateSchema(['v' => 1], $schema);
            self::fail('The validation was not stopped.');
        } catch (ValidationException $exception) {
            self::assertSame('The value takes too much work to validate', $exception->getMessage());
        } finally {
            if ($nesting !== false) {
                ini_set('xdebug.max_nesting_level', $nesting);
            }
        }
    }

    /**
     * @return array<string, array{array, mixed}> Schemas with a pattern that PHP cannot finish
     *                                            matching against the value.
     */
    public static function unfinishedPatterns(): array
    {
        $pattern = '^(?:\w|\s)*DROP';
        $text = str_repeat('a ', 100_000) . 'DROP';

        return [
            'pattern' => [['type' => 'string', 'pattern' => $pattern], $text],
            'not a pattern' => [['type' => 'string', 'not' => ['pattern' => $pattern]], $text],
            'pattern of a property name' => [
                ['type' => 'object', 'patternProperties' => [$pattern => false]],
                [$text => 1],
            ],
            'pattern of an evaluated property name' => [
                ['type' => 'object', 'not' => [
                    'anyOf' => [['patternProperties' => [$pattern => true]]],
                    'unevaluatedProperties' => false,
                ]],
                [$text => 1],
            ],
        ];
    }

    /**
     * PHP reports this like a text that does not match, which would let a client get past "not".
     */
    #[DataProvider('unfinishedPatterns')]
    public function testAPatternThatCannotBeFinishedIsNotTakenForAMismatch(array $schema, mixed $value): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The value takes too much work to validate');

        $this->validate($schema, $value);
    }

    public function testTheTimeOfAllMatchesTogetherIsBounded(): void
    {
        $schema = ['type' => 'array', 'items' => ['type' => 'string', 'not' => ['pattern' => '[a-z]{3,}\d']]];
        $text = str_repeat('a', 1_000) . '!';
        // PHP finishes each match, which takes a few milliseconds.
        $this->validate($schema, array_fill(0, 10, $text));

        $start = hrtime(true);
        try {
            $this->validate($schema, array_fill(0, 50_000, $text));
            self::fail('The validation was not stopped.');
        } catch (ValidationException $exception) {
            self::assertSame('The value takes too much work to validate', $exception->getMessage());
        }

        self::assertLessThan(15, (hrtime(true) - $start) / 1e9);
    }

    public function testShortTimesAddUp(): void
    {
        $limits = new ValidationLimits(static fn (): float => 0.0);

        // Exactly the limit.
        for ($i = 0; $i < 750_000; $i++) {
            $limits->spendTime(4_000);
        }

        $this->expectException(LimitExceededException::class);
        $limits->spendTime(1);
    }

    public function testTimeWithoutACpuDoesNotCount(): void
    {
        $waited = 5e9;
        $limits = new ValidationLimits(static function () use (&$waited): float {
            return $waited;
        });

        // 290,000 steps used the CPU for 2.9 seconds. The matches need 0.2 more, but take 3.1.
        $limits->spend(290_000);
        $waited += 2.9e9;
        $limits->spendTime(3.1e9);
        $limits->spend(10_000);

        // The same waiting time is not taken off twice.
        $this->expectException(LimitExceededException::class);
        $limits->spendTime(2.9e9);
    }

    public function testWaitingDuringOtherWorkIsNoCreditForMatches(): void
    {
        $waited = 0.0;
        $limits = new ValidationLimits(static function () use (&$waited): float {
            return $waited;
        });

        $waited = 20e9;
        $limits->spendTime(3.1e9);

        $this->expectException(LimitExceededException::class);
        $limits->spendTime(3.1e9);
    }

    #[TestWith(['1000000'])]
    #[TestWith(['1M'])]
    #[TestWith(['-1'])]
    public function testASingleLongTextIsGivenUpEarly(string $limit): void
    {
        $configured = ini_set('pcre.backtrack_limit', $limit);
        $start = hrtime(true);
        try {
            $this->validate(['type' => 'string', 'pattern' => '[a-z]{3,}\d'], str_repeat('a', 100_000) . '@');
            self::fail('The validation was not stopped.');
        } catch (ValidationException $exception) {
            self::assertSame('The value takes too much work to validate', $exception->getMessage());
            self::assertSame($limit, ini_get('pcre.backtrack_limit'));
        } finally {
            ini_set('pcre.backtrack_limit', $configured);
        }

        // About 20 seconds with the default limit of PHP.
        self::assertLessThan(5, (hrtime(true) - $start) / 1e9);
    }

    public function testALowerBacktrackLimitIsKept(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '100');
        try {
            // Needs more than 100, but less than 10,000.
            $this->validate(['type' => 'string', 'pattern' => '[a-z]{3,}\d'], str_repeat('a', 1_000) . '@');
            self::fail('The configured limit was raised.');
        } catch (ValidationException $exception) {
            self::assertSame('The value takes too much work to validate', $exception->getMessage());
            self::assertSame('100', ini_get('pcre.backtrack_limit'));
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function testManyCheapMatchesAreBoundedToo(): void
    {
        $patterns = [];
        for ($i = 0; $i < 200; $i++) {
            $patterns['^x' . $i] = true;
        }
        $names = [];
        for ($i = 0; $i < 100_000; $i++) {
            $names['n' . $i] = 1;
        }

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The value takes too much work to validate');

        $this->validate(['type' => 'object', 'patternProperties' => $patterns], $names);
    }

    public function testNothingIsMatchedOnceTheLimitIsReached(): void
    {
        $limits = new ValidationLimits();
        $matcher = new PatternMatcher($limits);
        self::assertTrue($matcher->matches('a', 'a'));

        $failures = 0;
        foreach (['^(?:\w|\s)*DROP' => str_repeat('a ', 100_000) . 'DROP', 'a' => 'a'] as $pattern => $text) {
            try {
                $matcher->matches($pattern, $text);
            } catch (LimitExceededException) {
                $failures++;
            }
        }

        self::assertSame(2, $failures);
    }

    public function testALongListIsMatchedWithAnOrdinaryPattern(): void
    {
        $this->validate(
            ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^[a-z0-9-]+$']],
            array_map(static fn (int $i): string => 'item-' . $i, range(1, 50_000))
        );
        $this->addToAssertionCount(1);
    }

    public function testUniqueItemsOfALongListAreCheckedInLinearTime(): void
    {
        $start = hrtime(true);

        $this->validate(['uniqueItems' => true], range(1, 50_000));

        // Comparing every pair would take minutes.
        self::assertLessThan(5, (hrtime(true) - $start) / 1e9);
    }

    public function testTellingListsFromObjectsIsBoundedToo(): void
    {
        $alternatives = [];
        for ($i = 0; $i < 200; $i++) {
            $alternatives[] = ['type' => 'object', 'properties' => ['k' => ['const' => $i], 'x' => ['type' => 'object']]];
        }
        $start = hrtime(true);

        try {
            $this->validate(
                ['type' => 'array', 'items' => ['anyOf' => $alternatives]],
                array_fill(0, 50_000, ['k' => 199, 'x' => []])
            );
            self::fail('The validation was not stopped.');
        } catch (ValidationException $exception) {
            self::assertSame('The value takes too much work to validate', $exception->getMessage());
        }
        // About 2 seconds, and several times that with Xdebug. Without a bound it takes minutes.
        self::assertLessThan(60, (hrtime(true) - $start) / 1e9);
    }

    public function testReferencesMayLeadIntoEachOther(): void
    {
        $schema = [
            'components' => ['pet' => ['type' => 'object', 'properties' => ['status' => ['enum' => ['a', 'b']]]]],
            'properties' => [
                's' => ['$ref' => '#/components/pet/properties/status'],
                'p' => ['$ref' => '#/components/pet'],
            ],
        ];
        new SchemaValidator()->validateSchema(['s' => 'a', 'p' => ['status' => 'a']], $schema);

        $this->expectException(ValidationException::class);
        new SchemaValidator()->validateSchema(['s' => 'a', 'p' => ['status' => 'c']], $schema);
    }

    /**
     * @return array<string, array{array}> Schemas in which "v" has to be an object with an integer "n".
     */
    public static function referencesToUnknownKeywords(): array
    {
        $target = ['type' => 'object', 'properties' => ['n' => ['$ref' => '#/parts/y']]];
        $parts = ['x' => $target, 'y' => ['enum' => [1, 2]]];

        return [
            'local' => [['parts' => $parts, 'properties' => ['v' => ['$ref' => '#/parts/x']]]],
            'relative' => [[
                '$id' => 'https://example.com/root.json',
                'parts' => $parts,
                'properties' => ['v' => ['$ref' => 'root.json#/parts/x']],
            ]],
            'into a schema with an id of its own' => [[
                '$id' => 'https://example.com/a',
                '$defs' => ['b' => ['$id' => 'https://example.com/b', 'parts' => $parts]],
                'properties' => ['v' => ['$ref' => 'https://example.com/b#/parts/x']],
            ]],
        ];
    }

    #[DataProvider('referencesToUnknownKeywords')]
    public function testASchemaUnderAnUnknownKeywordIsPreparedLikeAnyOther(array $schema): void
    {
        new SchemaValidator()->assertUsable($schema);
        new SchemaValidator()->validateSchema(['v' => ['n' => 1]], $schema);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Value at "v.n" must be one of the allowed values');
        new SchemaValidator()->validateSchema(['v' => ['n' => 3]], $schema);
    }

    public function testLongNamesDoNotUseUpTheMemory(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('The value takes too much work to validate');

        $this->validate(
            ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'object']]],
            [str_repeat('a', 100_000) => array_fill(0, 20_000, [])]
        );
    }

    public function testALongEnumIsNotSearchedForEveryItem(): void
    {
        $start = hrtime(true);

        $this->validate(
            ['type' => 'array', 'items' => ['enum' => array_map(static fn (int $i): string => 'value ' . $i, range(1, 2_000))]],
            array_fill(0, 20_000, 'value 2000')
        );

        self::assertLessThan(5, (hrtime(true) - $start) / 1e9);
    }

    /**
     * @return array<string, array{array, mixed, bool}> Values whose validation once took a time
     *                                                   that doubled with every level.
     */
    public static function nested(): array
    {
        $any = ['anyOf' => [
            ['type' => 'integer'],
            ['type' => 'array', 'items' => ['$ref' => '#/$defs/n']],
            ['type' => 'object', 'additionalProperties' => ['$ref' => '#/$defs/n']],
        ]];
        $tree = [
            'type' => 'object',
            'properties' => ['name' => true],
            'anyOf' => [['properties' => ['child' => ['$ref' => '#/$defs/n']]]],
            'unevaluatedProperties' => false,
        ];
        $null = null;
        $one = 1;
        $valid = ['name' => 'x'];
        $invalid = ['nam' => 'x'];
        for ($i = 0; $i < 22; $i++) {
            [$null, $one] = [[$null], [$one]];
            [$valid, $invalid] = [['child' => $valid], ['child' => $invalid]];
        }

        return [
            'list or object, invalid' => [$any, $null, false],
            'list or object, valid' => [$any, $one, true],
            'unevaluated properties, invalid' => [$tree, $invalid, false],
            'unevaluated properties, valid' => [$tree, $valid, true],
        ];
    }

    #[DataProvider('nested')]
    public function testANestedValueIsValidatedOncePerSchema(array $definition, mixed $value, bool $isValid): void
    {
        $nesting = ini_set('xdebug.max_nesting_level', '-1');
        $message = null;
        try {
            new SchemaValidator()->validateSchema(['v' => $value], [
                '$defs' => ['n' => $definition],
                'properties' => ['v' => ['$ref' => '#/$defs/n']],
            ]);
        } catch (ValidationException $exception) {
            $message = $exception->getMessage();
        } finally {
            if ($nesting !== false) {
                ini_set('xdebug.max_nesting_level', $nesting);
            }
        }

        self::assertSame($isValid, $message === null, (string) $message);
        self::assertStringNotContainsString('too much work', (string) $message);
    }

    public function testALargeValueIsComparedWithSmallOnesWithoutReadingIt(): void
    {
        $choices = array_map(static fn (int $i): array => ['const' => 'c' . $i], range(1, 20));
        $start = hrtime(true);

        try {
            $this->validate(['oneOf' => $choices], range(1, 50_000));
            self::fail('The value was accepted.');
        } catch (ValidationException $exception) {
            self::assertSame('Value at "v" must match exactly one of the alternatives', $exception->getMessage());
        }
        self::assertLessThan(5, (hrtime(true) - $start) / 1e9);
    }

    private function validate(array $schema, mixed $value): void
    {
        new SchemaValidator()->validateSchema(['v' => $value], [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            '$defs' => [
                'name' => ['type' => 'string'],
                'tree' => self::TREE,
                'anchor' => ['$anchor' => 'anchor', 'type' => 'object'],
            ],
            'type' => 'object',
            'properties' => ['v' => $schema],
        ]);
    }
}
