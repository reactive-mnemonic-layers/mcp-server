<?php

namespace Alcedo\Rml\McpServer\Contract;

/**
 * Interface for classes that can expose MCP `_meta` data, as defined by
 * the MCP specification.
 */
interface MetaAwareClass
{
    /**
     * @return array
     */
    public static function getMeta(): array;
}
