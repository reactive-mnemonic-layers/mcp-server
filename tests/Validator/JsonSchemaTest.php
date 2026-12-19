<?php

namespace Alcedo\Rml\McpServer\Tests\Validator;

use Alcedo\Rml\McpServer\Exception\InvalidSchemaException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Validator\SchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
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
            'multipleOf' => [['multipleOf' => 0.01], 19.99, 19.999],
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
            'a real object' => [['type' => 'object'], (object) []],
        ];
    }

    #[DataProvider('emptyArrays')]
    public function testAnEmptyArrayIsTakenForWhatTheSchemaExpects(array $schema, mixed $value): void
    {
        $this->validate($schema, $value);

        $this->addToAssertionCount(1);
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
            'network reference' => [['$ref' => 'https://example.com/schema.json'], 'Unresolved reference'],
            'file reference' => [['$ref' => 'file://' . __FILE__], 'Unresolved reference'],
            'missing target' => [['$ref' => '#/$defs/missing'], 'Unresolved reference'],
            'malformed keyword' => [['minProperties' => 'x'], 'The schema is not valid'],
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
            'exponential' => [['$ref' => '#/$defs/d0', '$defs' => $definitions]],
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

    public function testUniqueItemsOfALongListAreCheckedInLinearTime(): void
    {
        $start = hrtime(true);

        $this->validate(['uniqueItems' => true], range(1, 50_000));

        // Comparing every pair would take minutes.
        self::assertLessThan(5, (hrtime(true) - $start) / 1e9);
    }

    private function validate(array $schema, mixed $value): void
    {
        new SchemaValidator()->validateSchema(['v' => $value], [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            '$defs' => ['name' => ['type' => 'string'], 'tree' => self::TREE],
            'type' => 'object',
            'properties' => ['v' => $schema],
        ]);
    }
}
