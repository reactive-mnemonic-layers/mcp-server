<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\McpServer\McpErrorCodes;

/**
 * Thrown when a request's Streamable HTTP headers (`MCP-Protocol-Version`,
 * `Mcp-Method`, `Mcp-Name`) are missing, or do not match the corresponding
 * value in the request body, as defined by the MCP specification's Server
 * Validation rules for the Streamable HTTP transport.
 */
class HeaderMismatchException extends ProcedureException
{
    /**
     * Creates the exception for a required header that is missing entirely.
     *
     * @param string $header The name of the missing header.
     *
     * @return self
     */
    public static function forMissingHeader(string $header): self
    {
        return new self(
            sprintf('Header mismatch: the "%s" header is required but missing.', $header),
            McpErrorCodes::HEADER_MISMATCH->value,
            ['header' => $header],
            400
        );
    }

    /**
     * Creates the exception for a header value that does not match the
     * corresponding value in the request body.
     *
     * @param string $header The name of the mismatched header.
     * @param string $headerValue The value carried by the header.
     * @param string $bodyValue The corresponding value found in the request body.
     *
     * @return self
     */
    public static function forMismatch(string $header, string $headerValue, string $bodyValue): self
    {
        return new self(
            sprintf(
                'Header mismatch: %s header value "%s" does not match body value "%s".',
                $header,
                $headerValue,
                $bodyValue
            ),
            McpErrorCodes::HEADER_MISMATCH->value,
            ['header' => $header, 'headerValue' => $headerValue, 'bodyValue' => $bodyValue],
            400
        );
    }
}
