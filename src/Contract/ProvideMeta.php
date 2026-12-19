<?php

namespace Alcedo\Rml\McpServer\Contract;

/**
 * Interface for a tool that contributes additional `_meta` entries to the
 * result of its own execution, as defined by the MCP specification.
 */
interface ProvideMeta
{
    /**
     * @return array The `_meta` entries to merge into the tool call result.
     */
    public function getMeta(): array;
}
