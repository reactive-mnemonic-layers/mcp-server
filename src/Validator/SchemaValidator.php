<?php

namespace Alcedo\Rml\McpServer\Validator;

use Alcedo\Rml\McpServer\Contract\Validator;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;

/**
 * Validates that a value is either an empty schema or a JSON Schema
 * object.
 */
class SchemaValidator implements Validator
{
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
     * Validates that the given arguments satisfy the given JSON Schema, as
     * described by the "tools/list" specification of MCP. A JSON Schema
     * "object" is represented as an associative array in the arguments.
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
     * @throws ValidationException If the arguments do not satisfy the schema.
     */
    public function validateSchema(ContentBlock|array $arguments, array $schema): void
    {
        if ($arguments instanceof ContentBlock) {
            $arguments = $arguments->outputParameters();
        }

        $this->validateAgainstSchema($arguments, $schema, '');
    }

    /**
     * Recursively validates a value against a (sub)schema.
     *
     * @param mixed $value The value to validate.
     * @param array $schema The (sub)schema to validate the value against.
     * @param string $path The dot-separated path to $value, used for error messages.
     *
     * @return void
     *
     * @throws ValidationException If the value does not satisfy the schema.
     */
    private function validateAgainstSchema(mixed $value, array $schema, string $path): void
    {
        if ($schema === []) {
            return;
        }

        if (array_key_exists('enum', $schema) && !in_array($value, $schema['enum'], true)) {
            throw new ValidationException(sprintf('Value at "%s" must be one of the allowed values', $path ?: 'root'));
        }

        $type = $schema['type'] ?? null;
        if ($type !== null && !$this->matchesType($value, $type)) {
            $expected = is_array($type) ? implode('|', $type) : $type;

            throw new ValidationException(sprintf('Value at "%s" must be of type "%s"', $path ?: 'root', $expected));
        }

        match (true) {
            $type === 'object' => $this->validateObject($value, $schema, $path),
            $type === 'array' => $this->validateArray($value, $schema, $path),
            $type === 'string' => $this->validateString($value, $schema, $path),
            $type === 'integer' || $type === 'number' => $this->validateNumber($value, $schema, $path),
            default => null,
        };
    }

    /**
     * @param mixed $value The value to check.
     * @param string|array $type A JSON Schema type, or a list of alternative types.
     *
     * @return bool
     */
    private function matchesType(mixed $value, string|array $type): bool
    {
        if (is_array($type)) {
            return array_any($type, fn($alternative) => $this->matchesType($value, $alternative));
        }

        return match ($type) {
            'object' => is_array($value),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            default => true,
        };
    }

    /**
     * @param array $value The associative array to validate as a JSON Schema object.
     * @param array $schema The object schema, may define "properties", "required" and "additionalProperties".
     * @param string $path The dot-separated path to $value, used for error messages.
     *
     * @return void
     *
     * @throws ValidationException If the object does not satisfy the schema.
     */
    private function validateObject(array $value, array $schema, string $path): void
    {
        foreach ($schema['required'] ?? [] as $requiredProperty) {
            if (!array_key_exists($requiredProperty, $value)) {
                throw new ValidationException(sprintf('Missing required property "%s"', $this->childPath($path, $requiredProperty)));
            }
        }

        $properties = $schema['properties'] ?? [];
        foreach ($properties as $property => $propertySchema) {
            if (array_key_exists($property, $value)) {
                $this->validateAgainstSchema($value[$property], $propertySchema, $this->childPath($path, $property));
            }
        }

        if (($schema['additionalProperties'] ?? true) === false) {
            foreach (array_keys($value) as $key) {
                if (!array_key_exists($key, $properties)) {
                    throw new ValidationException(sprintf('Unexpected property "%s"', $this->childPath($path, (string) $key)));
                }
            }
        }
    }

    /**
     * @param array $value The array to validate as a JSON Schema array.
     * @param array $schema The array schema, may define "items", "minItems" and "maxItems".
     * @param string $path The dot-separated path to $value, used for error messages.
     *
     * @return void
     *
     * @throws ValidationException If the array does not satisfy the schema.
     */
    private function validateArray(array $value, array $schema, string $path): void
    {
        if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
            throw new ValidationException(sprintf('Array at "%s" must contain at least %d item(s)', $path ?: 'root', $schema['minItems']));
        }

        if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
            throw new ValidationException(sprintf('Array at "%s" must contain at most %d item(s)', $path ?: 'root', $schema['maxItems']));
        }

        if (isset($schema['items'])) {
            foreach ($value as $index => $item) {
                $this->validateAgainstSchema($item, $schema['items'], $this->childPath($path, (string) $index));
            }
        }
    }

    /**
     * @param string $value The string to validate.
     * @param array $schema The string schema, may define "minLength", "maxLength" and "pattern".
     * @param string $path The dot-separated path to $value, used for error messages.
     *
     * @return void
     *
     * @throws ValidationException If the string does not satisfy the schema.
     */
    private function validateString(string $value, array $schema, string $path): void
    {
        if (isset($schema['minLength']) && strlen($value) < $schema['minLength']) {
            throw new ValidationException(sprintf('String at "%s" must be at least %d character(s) long', $path ?: 'root', $schema['minLength']));
        }

        if (isset($schema['maxLength']) && strlen($value) > $schema['maxLength']) {
            throw new ValidationException(sprintf('String at "%s" must be at most %d character(s) long', $path ?: 'root', $schema['maxLength']));
        }

        if (isset($schema['pattern']) && !preg_match('/' . str_replace('/', '\/', $schema['pattern']) . '/', $value)) {
            throw new ValidationException(sprintf('String at "%s" does not match the required pattern', $path ?: 'root'));
        }
    }

    /**
     * @param int|float $value The number to validate.
     * @param array $schema The number schema, may define "minimum" and "maximum".
     * @param string $path The dot-separated path to $value, used for error messages.
     *
     * @return void
     *
     * @throws ValidationException If the number does not satisfy the schema.
     */
    private function validateNumber(int|float $value, array $schema, string $path): void
    {
        if (isset($schema['minimum']) && $value < $schema['minimum']) {
            throw new ValidationException(sprintf('Number at "%s" must be greater than or equal to %s', $path ?: 'root', $schema['minimum']));
        }

        if (isset($schema['maximum']) && $value > $schema['maximum']) {
            throw new ValidationException(sprintf('Number at "%s" must be less than or equal to %s', $path ?: 'root', $schema['maximum']));
        }
    }

    /**
     * @param string $path The parent path.
     * @param string $segment The child segment to append.
     *
     * @return string
     */
    private function childPath(string $path, string $segment): string
    {
        return $path === '' ? $segment : $path . '.' . $segment;
    }
}
