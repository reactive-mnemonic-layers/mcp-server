<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Model\Server;

/**
 * MCP procedure group exposing the "resources/*" JSON-RPC methods.
 * Currently exposes no procedures.
 */
class ResourcesProcedure implements McpProcedure
{
    /**
     * @param Server $server The server the procedures are being registered for.
     *
     * @return array
     */
    public function getProceduresMap(Server $server): array
    {
        return [];
    }
}
