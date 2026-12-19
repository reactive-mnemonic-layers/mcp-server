<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Thrown by a transport when the outgoing JSON-RPC response cannot be
 * encoded or written to its underlying channel.
 */
class OutputWriteFailedException extends \RuntimeException
{
    // ...
}
