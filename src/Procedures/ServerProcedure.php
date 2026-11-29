<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Exception\DeliberateErrorException;
use Alcedo\Rml\McpServer\McpErrorCodes;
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
     * @throws DeliberateErrorException UNSUPPORTED_PROTOCOL if the requested protocol version is
     *                                   not supported, with the supported and requested versions
     *                                   as its data and the {@see UnsupportedProtocolVersionError}
     *                                   describing the mismatch as its previous exception. Raised as
     *                                   a JSON-RPC ErrorException (rather than the ProcedureException
     *                                   itself), since the JSON-RPC server only carries an
     *                                   ErrorException's code, message and data into the response
     *                                   and reports anything else as INTERNAL_ERROR.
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
            $versionError = UnsupportedProtocolVersionError::requestedVersionNotSupported(
                $this->server->supportedVersions(),
                (string) $params['protocolVersion']
            );

            throw DeliberateErrorException::of(
                McpErrorCodes::UNSUPPORTED_PROTOCOL,
                $versionError,
                $versionError->getData(),
                $versionError->getMessage()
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
