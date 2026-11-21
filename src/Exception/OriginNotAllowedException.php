<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

/**
 * Thrown when a request's `Origin` header is present and not allowed,
 * as the MCP specification requires servers to validate to prevent DNS
 * rebinding attacks on the Streamable HTTP transport.
 */
class OriginNotAllowedException extends ProcedureException
{
    /**
     * Creates the exception for a disallowed Origin header.
     *
     * @param string $origin The Origin header value sent by the client.
     *
     * @return self
     */
    public static function forOrigin(string $origin): self
    {
        return new self(
            sprintf('Origin "%s" is not allowed.', $origin),
            ErrorCodes::INVALID_REQUEST->value,
            ['origin' => $origin],
            403
        );
    }
}
