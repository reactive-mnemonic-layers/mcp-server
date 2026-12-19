<?php

namespace Alcedo\Rml\McpServer\Repository;

use Alcedo\Rml\McpServer\Model\Resource\ResourceContents;
use Alcedo\Rml\McpServer\Result\Resource\Resource;
use Alcedo\Rml\McpServer\Result\Resource\ResourceTemplate;
use Alcedo\Rml\McpServer\Result\Result;

/**
 * Interface for looking up the MCP resources exposed by a server.
 */
interface ResourcesContainer
{
    /**
     * @param string $cursor An opaque cursor identifying the page of resources to return,
     *                        or empty to start from the first page.
     *
     * @return Resource[] The resources for the requested page.
     */
    public function list(string $cursor = ''): array;

    /**
     * @param string $uri The uri of the resource to read.
     *
     * @return ResourceContents[]|Result The contents of the requested resource, or, when the
     *                                   container implements {@see \Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest}
     *                                   and needs more input to resolve the uri, a result (such
     *                                   as {@see \Alcedo\Rml\McpServer\Result\InputRequestsResult})
     *                                   returned to the client as-is.
     */
    public function read(string $uri): array|Result;

    /**
     * @param string $cursor An opaque cursor identifying the page of resource templates to
     *                        return, or empty to start from the first page.
     *
     * @return ResourceTemplate[] The resource templates for the requested page.
     */
    public function listTemplates(string $cursor = ''): array;
}
