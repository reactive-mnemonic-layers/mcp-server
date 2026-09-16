<?php

namespace Alcedo\Rml\McpServer\Repository;

use Psr\Container\ContainerInterface;

/**
 * Interface for looking up the MCP resources exposed by a server.
 */
interface ResourcesContainer extends ContainerInterface
{
    /**
     * @param string $cursor An opaque cursor identifying the page of resources to return,
     *                        or empty to start from the first page.
     *
     * @return array The resources for the requested page.
     */
    public function list(string $cursor = ''): array;

    /**
     * @param string $uri The uri of the resource to read.
     *
     * @return array The contents of the requested resource.
     */
    public function read(string $uri): array;
}
