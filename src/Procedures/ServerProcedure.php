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
     * Negotiates the protocol version with the client and returns the
     * server description on success.
     *
     * @param array $_meta The request's `_meta` bag; must carry
     *                     "io.modelcontextprotocol/protocolVersion" and may carry
     *                     "io.modelcontextprotocol/clientInfo".
     *
     * @return Result The negotiated server, wrapped in a {@see ServerResult}.
     *
     * @throws \InvalidArgumentException If no server has been associated with this procedure.
     * @throws UnsupportedProtocolVersionError If the requested protocol version is not supported.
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
