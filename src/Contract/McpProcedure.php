<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Model\Server;

/**
 * Interface for a group of related MCP JSON-RPC procedures (e.g. tools,
 * prompts, resources) that can register themselves with an MCP server.
 */
interface McpProcedure
{
    /**
     * Returns the map of JSON-RPC method names to `[serviceName]` or
     * `[serviceName, methodName]` procedure definitions this group exposes.
     *
     * @param Server $server The server the procedures are being registered for.
     *
     * @return array
     */
    public function getProceduresMap(Server $server): array;
}
