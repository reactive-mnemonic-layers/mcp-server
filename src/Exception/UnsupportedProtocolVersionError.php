<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\McpServer\McpErrorCodes;

/**
 * Thrown when the MCP protocol version requested by the client is not
 * among the versions supported by the server.
 */
class UnsupportedProtocolVersionError extends ProcedureException
{
    /**
     * Creates the exception for an unsupported protocol version.
     *
     * @param string[] $supported The protocol versions supported by the server.
     * @param string $requested The protocol version requested by the client.
     *
     * @return self
     */
    public static function requestedVersionNotSupported(array $supported, string $requested): self
    {
        return new self('Unsupported protocol version', McpErrorCodes::UNSUPPORTED_PROTOCOL->value, [
            'supported' => $supported,
            'requested' => $requested,
        ], 400);
    }
}
