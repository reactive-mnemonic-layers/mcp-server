<?php

namespace Alcedo\Rml\McpServer\Repository;

use Alcedo\Rml\McpServer\Model\Tool\ListToolsResult;
use Alcedo\Rml\McpServer\Model\Tool\Tool;
use Psr\Container\ContainerInterface;

/**
 * Interface for looking up MCP {@see Tool} definitions.
 *
 * @method Tool|null get(string $id)
 */
interface ToolsContainer extends ContainerInterface
{
    /**
     * @param string $cursor An opaque cursor identifying the page of tools to return.
     *
     * @return Tool[]
     */
    public function list(string $cursor): array;
}
