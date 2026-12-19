<?php

namespace Alcedo\Rml\McpServer\Contract;

/**
 * Interface for value validators.
 */
interface Validator
{
    /**
     * Validates the given value.
     *
     * @param mixed $value The value to validate.
     *
     * @return void
     *
     * @throws \InvalidArgumentException If the value is invalid.
     */
    public function validate(mixed $value): void;
}
