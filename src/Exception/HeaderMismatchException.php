<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\McpServer\McpErrorCodes;

/**
 * Thrown when a request's Streamable HTTP headers (`MCP-Protocol-Version`,
 * `Mcp-Method`, `Mcp-Name`, `Mcp-Param-*`) are missing or malformed, or do not match the corresponding
 * value in the request body, as defined by the MCP specification's Server
 * Validation rules for the Streamable HTTP transport.
 *
 * Distinct from {@see MissingHeaderException}: that one reports a generic
 * malformed request (e.g. a missing `Content-Type`) under the standard
 * `INVALID_REQUEST` JSON-RPC code. This one is specifically for the
 * headers above, whose "missing or mismatched" failure the specification
 * explicitly enumerates as a `HeaderMismatch` (-32020) condition — a
 * different code is correct here, not an inconsistency to resolve.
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

    /**
     * Creates the exception for a header value with characters that must be encoded, or
     * that is not encoded correctly or sent more than once. The value is left out: it may not be valid UTF-8,
     * which a JSON response cannot hold.
     *
     * @param string $header The name of the malformed header.
     *
     * @return self
     */
    public static function forMalformedValue(string $header): self
    {
        return new self(
            sprintf('Header mismatch: the value of the "%s" header is malformed.', $header),
            McpErrorCodes::HEADER_MISMATCH->value,
            ['header' => $header],
            400
        );
    }

    /**
     * Creates the exception for arguments without names, which cannot be compared with the
     * headers that repeat named ones.
     *
     * @return self
     */
    public static function forUnnamedArguments(): self
    {
        return new self(
            'Header mismatch: the arguments must be passed by name to be compared with the headers.',
            McpErrorCodes::HEADER_MISMATCH->value,
            [],
            400
        );
    }

    /**
     * Creates the exception for a header that repeats a parameter the request body does
     * not have.
     *
     * @param string $header The name of the unexpected header.
     *
     * @return self
     */
    public static function forUnexpectedHeader(string $header): self
    {
        return new self(
            sprintf('Header mismatch: the "%s" header has no corresponding value in the body.', $header),
            McpErrorCodes::HEADER_MISMATCH->value,
            ['header' => $header],
            400
        );
    }
}
