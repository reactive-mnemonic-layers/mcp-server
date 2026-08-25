<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Thrown when the MCP protocol version requested by the client is not
 * among the versions supported by the server.
 */
class UnsupportedProtocolVersionError extends ProcedureException
{
    private const ERROR_CODE = -32022;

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
        return new self('Unsupported protocol version', self::ERROR_CODE, [
            'supported' => $supported,
            'requested' => $requested,
        ]);
    }
}
