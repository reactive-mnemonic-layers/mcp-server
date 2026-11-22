<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

/**
 * Thrown when a request body is a JSON-RPC batch. The MCP specification's
 * 2026-07-28 revision removed batching: every JSON-RPC message is its own
 * HTTP POST on Streamable HTTP, and its own line on stdio.
 */
class BatchRequestNotSupportedException extends ProcedureException
{
    /**
     * Creates the exception for a rejected batch request.
     *
     * @param string $perMessageUnit How the transport expects each message to be sent,
     *                               used in the exception message (e.g. "HTTP POST", "line").
     * @param int $httpCode The HTTP status code to report, ignored by transports with no
     *                       concept of one (e.g. stdio).
     *
     * @return self
     */
    public static function create(string $perMessageUnit = 'HTTP POST', int $httpCode = 400): self
    {
        return new self(
            sprintf('Batch requests are not supported; send every JSON-RPC message as its own %s.', $perMessageUnit),
            ErrorCodes::INVALID_REQUEST->value,
            [],
            $httpCode
        );
    }
}
