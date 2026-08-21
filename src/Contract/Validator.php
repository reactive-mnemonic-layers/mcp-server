<?php

namespace Alcedo\Rml\McpServer\Contract;

interface Validator
{
    public function validate(mixed $value): void;
}
