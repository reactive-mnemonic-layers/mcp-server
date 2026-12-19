<?php

namespace Alcedo\Rml\McpServer\Contract;

/**
 * Interface for classes that can expose the JSON Schema describing their
 * expected input and output.
 */
interface SchemaAwareClass
{
    /**
     * @return array
     */
    public static function getInputSchema(): array;

    /**
     * @return array
     */
    public static function getOutputSchema(): array;
}
