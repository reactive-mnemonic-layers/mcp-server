<?php

namespace Alcedo\Rml\McpServer\Validator;

use Alcedo\Rml\McpServer\Contract\Validator;
use InvalidArgumentException;

/**
 * Validates that a value matches the name pattern expected by
 * function-calling APIs.
 */
class NameValidator implements Validator
{
    /**
     * @param mixed $value The value to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the value is not a valid name.
     */
    public function validate(mixed $value): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            throw new InvalidArgumentException('Invalid name');
        }
    }
}
