<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Result\Resource\ListResourceResult;

/**
 * MCP procedure group exposing the "resources/*" JSON-RPC methods.
 * Currently, it exposes no procedures.
 */
class ResourcesProcedure implements McpProcedure, McpPrimitive
{
    public function list(array $_meta): ListResourceResult
    {
        return new ListResourceResult('complete', []);
    }

    /**
     * @param Server $server The server the procedures are being registered for.
     *
     * @return array
     */
    public function getProceduresMap(Server $server): array
    {
        return [
            'resources/list' => [static::class, 'list'],
        ];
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
