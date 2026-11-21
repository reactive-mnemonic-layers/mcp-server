<?php

namespace Alcedo\Rml\McpServer\Validator;

use Alcedo\Rml\McpServer\Contract\Validator;
use Alcedo\Rml\McpServer\Exception\ValidationException;

/**
 * Validates that a value matches the name pattern expected by
 * function-calling APIs.
 */
class NameValidator implements Validator
{
    /**
     * @param mixed $value The value to validate.
     * @param string $label What the value identifies, used in the exception message
     *                      (e.g. "tool name", "prompt name") so callers validating several
     *                      different kinds of names can tell them apart.
     *
     * @return void
     *
     * @throws ValidationException If the value is not a valid name.
     */
    public function validate(mixed $value, string $label = 'name'): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            throw new ValidationException('Invalid ' . $label);
        }
    }
}
