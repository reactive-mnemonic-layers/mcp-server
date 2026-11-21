<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

/**
 * Thrown when a Streamable HTTP request body is a JSON-RPC batch. The MCP
 * specification's 2026-07-28 revision removed batching from the Streamable
 * HTTP transport: every JSON-RPC message is its own HTTP POST.
 */
class BatchRequestNotSupportedException extends ProcedureException
{
    /**
     * Creates the exception for a rejected batch request.
     *
     * @return self
     */
    public static function create(): self
    {
        return new self(
            'Batch requests are not supported; send every JSON-RPC message as its own HTTP POST.',
            ErrorCodes::INVALID_REQUEST->value,
            [],
            400
        );
    }
}
