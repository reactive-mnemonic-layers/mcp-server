<?php

namespace Alcedo\Rml\McpServer\Contract;

interface SchemaAwareClass
{
    public static function getInputSchema(): array;

    public static function getOutputSchema(): array;
}
