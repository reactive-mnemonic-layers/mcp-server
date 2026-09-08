<?php

namespace Alcedo\Rml\McpServer\Repository;

use Alcedo\Rml\McpServer\Attribute\McpTool;
use Psr\Container\ContainerInterface;

/**
 * Interface for looking up MCP {@see McpTool} definitions.
 */
interface ToolsContainer extends ContainerInterface
{
    /**
     * @param string $cursor An opaque cursor identifying the page of tools to return.
     *
     * @return McpTool[]
     */
    public function list(string $cursor): array;
}
