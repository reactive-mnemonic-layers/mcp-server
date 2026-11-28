<?php

namespace Alcedo\Rml\McpServer;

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
     */
    case RATE_LIMITED = -32029;

    /**
     * The resource requested by "resources/read" does not exist, as recommended by
     * the MCP specification.
     */
    case RESOURCE_NOT_FOUND = -32002;
}
