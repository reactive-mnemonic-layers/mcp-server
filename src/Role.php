<?php

namespace Alcedo\Rml\McpServer;

/**
 * The intended recipient of a piece of content or a prompt message,
 * as defined by the MCP specification.
 */
enum Role: string
{
    case User = 'user';
    case Assistant = 'assistant';
}
