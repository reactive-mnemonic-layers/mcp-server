<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Thrown by a transport when the incoming JSON-RPC request cannot be read
 * or decoded from its underlying channel.
 */
class InputReadFailedException extends \RuntimeException
{
    // ...
}
