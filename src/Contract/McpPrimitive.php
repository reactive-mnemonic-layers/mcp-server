<?php

namespace Alcedo\Rml\McpServer\Contract;

interface McpPrimitive
{
    public function name(): string;

    public function capabilities(): array;
}
