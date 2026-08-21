<?php

namespace Alcedo\Rml\McpServer\Validator;

use Alcedo\Rml\McpServer\Contract\Validator;
use InvalidArgumentException;

class NameValidator implements Validator
{
    public function validate(mixed $value): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            throw new InvalidArgumentException('Invalid name');
        }
    }
}
