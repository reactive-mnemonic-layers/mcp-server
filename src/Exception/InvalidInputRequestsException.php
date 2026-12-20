<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Thrown when a tool, prompt or resources container asks the client for input in a way MCP
 * does not allow. Unlike other validation failures, this is never the fault of the client.
 */
class InvalidInputRequestsException extends ValidationException
{
    // ...
}
