<?php

namespace Alcedo\Rml\McpServer\Validator;

use Alcedo\Rml\McpServer\Contract\Validator;
use Alcedo\Rml\McpServer\Exception\ValidationException;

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
     *
     * @return void
     *
     * @throws ValidationException If the schema is not a JSON Schema object.
     */
    public function validate(mixed $value): void
    {
        if (!is_array($value) || ($value !== [] && ($value['type'] ?? null) !== 'object')) {
            throw new ValidationException('Tool schema must be a JSON Schema object');
        }
    }
}
