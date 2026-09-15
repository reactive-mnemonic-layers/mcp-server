<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Model\Server;

/**
 * MCP procedure group exposing the "resources/*" JSON-RPC methods.
 * Currently, exposes no procedures.
 */
class ResourcesProcedure implements McpProcedure, McpPrimitive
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

    /**
     * @return string The primitive name under which the capabilities are advertised.
     */
    public function name(): string
    {
        return 'resources';
    }

    /**
     * @return array The capability flags advertised for the resources primitive.
     */
    public function capabilities(): array
    {
        return [
            'listChanged' => true,
            'subscribe' => true
        ];
    }
}
