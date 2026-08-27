<?php

namespace Alcedo\Rml\McpServer\Repository;

use Alcedo\Rml\McpServer\Model\Tool\ListToolsResult;
use Alcedo\Rml\McpServer\Model\Tool\Tool;
use Psr\Container\ContainerInterface;

/**
 * Interface for looking up MCP {@see Tool} definitions.
 */
interface ToolsContainer extends ContainerInterface
{
    /**
     * @param string $cursor An opaque cursor identifying the page of tools to return.
     *
     * @return array
     */
    public function list(string $cursor): array;

    /**
     * Computes and returns the next cursor based on the provided previous cursor.
     *
     * @param string $prevCursor The cursor value to determine the next position.
     *
     * @return string The calculated next cursor.
     */
    public function nextCursor(string $prevCursor): string;
}
