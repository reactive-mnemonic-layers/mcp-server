<?php

namespace Alcedo\Rml\McpServer;

/**
 * MCP-specific JSON-RPC error codes, additional to the codes defined by
 * the base JSON-RPC 2.0 specification.
 */
enum McpErrorCodes: int
{
    /**
     * The MCP protocol version requested by the client is not supported
     * by the server.
     */
    case UNSUPPORTED_PROTOCOL = -32022;
}
