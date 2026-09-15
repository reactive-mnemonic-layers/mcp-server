<?php

namespace Alcedo\Rml\McpServer\Contract;

/**
 * Interface for an MCP primitive (tools, prompts, resources) that
 * contributes a named capability entry to the server it is registered
 * with, as defined by the MCP specification.
 */
interface McpPrimitive
{
    /**
     * @return string The primitive's name, used as the key under which its
     *                capabilities are advertised (e.g. "tools", "prompts").
     */
    public function name(): string;

    /**
     * @return array The capability flags advertised for this primitive,
     *               e.g. ["listChanged" => true].
     */
    public function capabilities(): array;
}
