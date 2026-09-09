<?php

namespace Alcedo\Rml\McpServer\Repository;

/**
 * Interface for looking up the MCP prompts exposed by a server.
 */
interface PromptsContainer
{
    /**
     * @param string $cursor An opaque cursor identifying the page of prompts to return,
     *                        or empty to start from the first page.
     *
     * @return array The prompts for the requested page.
     */
    public function list(string $cursor = ''): array;
}
