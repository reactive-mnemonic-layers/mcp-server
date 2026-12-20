<?php

namespace Alcedo\Rml\McpServer\Validator;

use Alcedo\Rml\McpServer\Contract\Validator;
use Alcedo\Rml\McpServer\Exception\InvalidSchemaException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Validator\JsonSchema\LimitedSchemaParser;
use Alcedo\Rml\McpServer\Validator\JsonSchema\LimitExceededException;
use Alcedo\Rml\McpServer\Validator\JsonSchema\SchemaPreparer;
use Alcedo\Rml\McpServer\Validator\JsonSchema\Subschemas;
use Alcedo\Rml\McpServer\Validator\JsonSchema\ValidationLimits;
use JsonException;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\SchemaLoader;

/**
 * Validates that a value is either an empty schema or a JSON Schema
 * object, and values against such a schema.
 */
class SchemaValidator implements Validator
{
    /**
     * The highest "pcre.backtrack_limit" during a validation. A compromise: a higher one leaves
     * more time to patterns that backtrack, while every repetition of a group counts towards it,
     * so that "(?:[a-z]{4})*" already fails on a valid text of about 40,000 characters.
     */
    private const int BACKTRACK_LIMIT = 10_000;

    /**
     * Validates that a given, non-empty schema is a JSON Schema object.
     *
     * @param array $value The schema to validate.
     * @param string $label What the schema describes, used in the exception message (e.g.
     *                      "Tool schema", "Elicitation requested schema") so callers validating
     *                      several different kinds of schemas can tell the errors apart.
     *
     * @return void
     *
     * @throws ValidationException If the schema is not a JSON Schema object.
     */
    public function validate(mixed $value, string $label = 'Tool schema'): void
    {
        if (!is_array($value) || ($value !== [] && ($value['type'] ?? null) !== 'object')) {
            throw new ValidationException($label . ' must be a JSON Schema object');
        }
    }

    /**
     * Validates that a value satisfies a JSON Schema in the 2020-12 dialect, or in draft-07
     * if its "$schema" says so. A "$ref" is only followed inside the schema.
     *
     * A {@see ContentBlock} may be passed directly, e.g. to check a tool's
     * result against its output schema; its outputParameters() are validated
     * in place of the block itself.
     *
     * @param ContentBlock|array $arguments The arguments, or content block, to validate.
     * @param array $schema The JSON Schema to validate the arguments against.
     *
     * @return void
     *
     * @throws InvalidSchemaException If the schema itself is malformed or not supported.
     * @throws ValidationException If the arguments do not satisfy the schema, or take too much
     *                             work to validate.
     */
    public function validateSchema(ContentBlock|array $arguments, array $schema): void
    {
        if ($schema === []) {
            return;
        }
        if ($arguments instanceof ContentBlock) {
            $arguments = $arguments->outputParameters();
        }

        $preparer = new SchemaPreparer();
        [$schema, $dialect] = $preparer->prepare($schema);
        try {
            // As the other side sees it: a value may hold objects that encode themselves.
            $arguments = json_decode(json_encode($arguments, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ValidationException('The value cannot be encoded as JSON', previous: $exception);
        }

        $error = $this->firstError($arguments, $schema, $dialect, $preparer);
        if ($error !== null) {
            throw new ValidationException($this->describe($error));
        }
    }

    /**
     * Checks that a schema can be used, before there is a value to validate.
     *
     * @param array $schema The JSON Schema.
     *
     * @return void
     *
     * @throws InvalidSchemaException If the schema is malformed or not supported.
     */
    public function assertUsable(array $schema): void
    {
        if ($schema === []) {
            return;
        }

        $preparer = new SchemaPreparer();
        [$schema, $dialect] = $preparer->prepare($schema);
        $parser = new LimitedSchemaParser(new ValidationLimits(), $preparer);
        $loader = new SchemaLoader($parser);
        try {
            $loader->loadObjectSchema($schema, null, $dialect);
            // Grows while it is walked, with the schemas that only a "$ref" leads to.
            for ($i = 0; $i < count($preparer->subschemas); $i++) {
                $subschema = $loader->loadObjectSchema($preparer->subschemas[$i]);
                $parser->check($subschema->info());
                $reference = $subschema->info()->data()->{'$ref'} ?? null;
                if ($reference !== null && Subschemas::referenced($loader, $subschema) === null) {
                    throw new InvalidSchemaException('The schema is not valid: Unresolved reference: ' . $reference);
                }
            }
        } catch (SchemaException $exception) {
            throw $this->invalidSchema($exception);
        }
    }

    /**
     * @param mixed $value The decoded value.
     * @param object $schema The prepared schema.
     * @param string $dialect The dialect of the schema.
     * @param SchemaPreparer $preparer What prepared the schema.
     *
     * @return ValidationError|null The first mismatch, or null if there is none.
     *
     * @throws ValidationException If the validation cannot be completed.
     */
    private function firstError(mixed $value, object $schema, string $dialect, SchemaPreparer $preparer): ?ValidationError
    {
        // Without a resolver, the loader only knows the schema itself: a "$ref" to another
        // address is an error, and nothing is ever read from the network or from a file.
        // Built anew each time, because loaded schemas are remembered by their "$id".
        $parser = new LimitedSchemaParser(new ValidationLimits(), $preparer);
        $validator = new CompliantValidator(new SchemaLoader($parser));
        $backtrackLimit = $this->lowerBacktrackLimit();

        try {
            return $validator->dataValidation($value, $schema, draft: $dialect);
        } catch (LimitExceededException $exception) {
            throw new ValidationException($exception->getMessage(), previous: $exception);
        } catch (SchemaException $exception) {
            throw $this->invalidSchema($exception);
        } finally {
            if ($backtrackLimit !== null) {
                ini_set('pcre.backtrack_limit', $backtrackLimit);
            }
        }
    }

    /**
     * Makes PHP give up earlier on a pattern. With its default, a single long text can keep a
     * process busy for minutes.
     *
     * @return string|null The limit to restore, or null if it was not changed.
     */
    private function lowerBacktrackLimit(): ?string
    {
        // Not a cast, which takes "1M" for 1.
        $limit = @ini_parse_quantity((string) ini_get('pcre.backtrack_limit'));
        // A negative one means none. Some hosts disable ini_set().
        if (($limit >= 0 && $limit <= self::BACKTRACK_LIMIT) || !function_exists('ini_set')) {
            return null;
        }

        $previous = ini_set('pcre.backtrack_limit', (string) self::BACKTRACK_LIMIT);

        return $previous === false ? null : $previous;
    }

    /**
     * @param SchemaException $exception What the library found wrong with a schema.
     *
     * @return InvalidSchemaException
     */
    private function invalidSchema(SchemaException $exception): InvalidSchemaException
    {
        return new InvalidSchemaException(
            'The schema is not valid: ' . $exception->getMessage(),
            previous: $exception
        );
    }

    /**
     * @param ValidationError $error The mismatch the library found.
     *
     * @return string What is wrong, and where. Never includes the value.
     */
    private function describe(ValidationError $error): string
    {
        // The outer errors only say that a part of the value is wrong. Those that the schema
        // offers a choice in are the exception: no single alternative is to blame.
        while ($error->subErrors() !== [] && !in_array($error->keyword(), ['anyOf', 'oneOf', 'contains'], true)) {
            $error = $error->subErrors()[0];
        }

        $segments = $error->data()->fullPath();
        $path = $segments === [] ? 'root' : implode('.', $segments);
        $args = $error->args();
        $child = static fn (mixed $name): string => implode('.', [...$segments, $name]);

        return match ($error->keyword()) {
            'type' => sprintf('Value at "%s" must be of type "%s"', $path, implode('|', (array) $args['expected'])),
            'enum' => sprintf('Value at "%s" must be one of the allowed values', $path),
            'const' => sprintf('Value at "%s" must be the only allowed value', $path),
            'required' => sprintf('Missing required property "%s"', $child($args['missing'][0])),
            'dependentRequired' => sprintf('Missing required property "%s"', $child($args['missing'])),
            'additionalProperties', 'unevaluatedProperties' => sprintf(
                'Unexpected property "%s"',
                $child(((array) ($args['properties'] ?? []))[0] ?? '')
            ),
            'minItems' => sprintf('Array at "%s" must contain at least %d item(s)', $path, $args['min']),
            'maxItems' => sprintf('Array at "%s" must contain at most %d item(s)', $path, $args['max']),
            'uniqueItems' => sprintf('Array at "%s" must not contain equal items', $path),
            'minLength' => sprintf('String at "%s" must be at least %d character(s) long', $path, $args['min']),
            'maxLength' => sprintf('String at "%s" must be at most %d character(s) long', $path, $args['max']),
            'pattern' => sprintf('String at "%s" does not match the required pattern', $path),
            'minimum' => sprintf('Number at "%s" must be greater than or equal to %s', $path, $args['limit']),
            'maximum' => sprintf('Number at "%s" must be less than or equal to %s', $path, $args['limit']),
            'exclusiveMinimum' => sprintf('Number at "%s" must be greater than %s', $path, $args['limit']),
            'exclusiveMaximum' => sprintf('Number at "%s" must be less than %s', $path, $args['limit']),
            'multipleOf' => sprintf('Number at "%s" must be a multiple of %s', $path, $args['divisor']),
            'anyOf' => sprintf('Value at "%s" must match at least one of the alternatives', $path),
            'oneOf' => sprintf('Value at "%s" must match exactly one of the alternatives', $path),
            '' => sprintf('Value at "%s" is not allowed', $path),
            default => sprintf('Value at "%s" does not satisfy "%s"', $path, $error->keyword()),
        };
    }
}
