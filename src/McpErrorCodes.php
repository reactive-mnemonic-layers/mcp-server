<?php

namespace Alcedo\Rml\McpServer;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\McpServer\Exception\ResourceNotFoundException;

/**
 * MCP-specific JSON-RPC error codes, additional to the codes defined by
 * the base JSON-RPC 2.0 specification.
 */
enum McpErrorCodes: int
{
    /**
     * The HTTP headers of a request do not match the corresponding values
     * in the request body, or a required header is missing or malformed.
     */
    case HEADER_MISMATCH = -32020;

    /**
     * Processing the request requires a capability the client did not
     * declare in its `clientCapabilities`.
     */
    case MISSING_REQUIRED_CLIENT_CAPABILITY = -32021;

    /**
     * The MCP protocol version requested by the client is not supported
     * by the server.
     */
    case UNSUPPORTED_PROTOCOL = -32022;

    /**
     * A "tools/call" invocation was denied by a {@see
     * \Alcedo\Rml\McpServer\RateLimit\RateLimitGuard} because the effective
     * rate limit for the call has been exceeded.
     *
     * Defined by this package, not by MCP, so it is outside the range JSON-RPC reserves
     * (-32768 to -32000).
     */
    case RATE_LIMITED = -31029;

    /**
     * "Resource not found" in earlier MCP versions. Never sent: the specification
     * replaced it by "Invalid params". See {@see ResourceNotFoundException}.
     */
    public const int LEGACY_RESOURCE_NOT_FOUND = -32002;

    /**
     * Translates an error code into one this package may send. Codes in the range
     * JSON-RPC reserves are sent only if JSON-RPC or MCP defines them; any other becomes
     * "Internal error", and the code for a missing resource in earlier MCP versions
     * becomes "Invalid params". -32000 to -32019 are kept: MCP gives them no meaning, but
     * tolerates existing uses.
     *
     * @param int $code The error code to translate.
     *
     * @return int
     */
    public static function toAllowedCode(int $code): int
    {
        return match (true) {
            $code === self::LEGACY_RESOURCE_NOT_FOUND => ErrorCodes::INVALID_PARAMS->value,
            $code < -32768, $code >= -32019, self::tryFrom($code) !== null => $code,
            !ErrorCodes::isServerError($code) && ErrorCodes::tryFrom($code) !== null => $code,
            default => ErrorCodes::INTERNAL_ERROR->value,
        };
    }
}
