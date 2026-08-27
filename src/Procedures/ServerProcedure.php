<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Exception\UnsupportedProtocolVersionError;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Result\ServerResult;

/**
 * MCP procedure group exposing the "server/*" JSON-RPC methods, currently
 * only "server/discover" used by clients to negotiate the protocol
 * version with the server.
 */
class ServerProcedure implements McpProcedure, ServerAware
{
    use ServerAwareTrait;

    /**
     * @param array $_meta
     *
     * @return Result
     *
     * @throws UnsupportedProtocolVersionError
     */
    public function discover(array $_meta): Result
    {
        $params = [
            'protocolVersion' => $_meta['io.modelcontextprotocol/protocolVersion'],
            'clientInfo' => $_meta['io.modelcontextprotocol/clientInfo'] ?? [],
        ];
        if (!$this->server) {
            throw new \InvalidArgumentException('No MCP server found', 404);
        }
        if (!$this->server->supportsVersion($params['protocolVersion'])) {
            throw UnsupportedProtocolVersionError::requestedVersionNotSupported(
                $this->server->supportedVersions(),
                $params['protocolVersion']
            );
        }

        return new ServerResult('complete', $this->server);
    }

    /**
     * @param Server $server The server the procedures are being registered for.
     *
     * @return array
     */
    public function getProceduresMap(Server $server): array
    {
        return [
            'server/discover' => [static::class, 'discover'],
        ];
    }
}
