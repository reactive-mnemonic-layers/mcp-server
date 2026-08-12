<?php

namespace Alcedo\Rml\McpServer;

/**
 * The intended recipient of a piece of content or a prompt message,
 * as defined by the MCP specification.
 */
enum Role: string
{
    /**
     * The end user interacting with the client.
     */
    case User = 'user';

    /**
     * The model behind the client.
     */
    case Assistant = 'assistant';
}
