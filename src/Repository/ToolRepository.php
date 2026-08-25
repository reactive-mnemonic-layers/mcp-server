<?php

namespace Alcedo\Rml\McpServer\Repository;

use Alcedo\Rml\McpServer\Model\Tool\ListToolsResult;
use Alcedo\Rml\McpServer\Model\Tool\Tool;

/**
 * Interface for looking up MCP {@see Tool} definitions.
 */
interface ToolRepository
{
    /**
     * @param string $cursor An opaque cursor identifying the page of tools to return.
     *
     * @return ListToolsResult
     */
    public function findList(string $cursor): ListToolsResult;

    /**
     * @param string $name The tool name to look up.
     *
     * @return Tool|null The matching tool, or null if none was found.
     */
    public function findByName(string $name): ?Tool;
}
