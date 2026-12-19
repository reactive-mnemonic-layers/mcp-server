<?php

namespace Alcedo\Rml\McpServer\Exception;

use InvalidArgumentException;

/**
 * Thrown when a server handed to a {@see \Alcedo\Rml\McpServer\Contract\ServerAware}
 * instance does not match the one it is already operating for (different
 * name or version).
 */
class ServerAssertingException extends InvalidArgumentException
{
    // ...
}
