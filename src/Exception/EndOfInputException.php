<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Thrown by {@see \Alcedo\Rml\McpServer\Transport\StdioTransport::read()} when the input
 * stream has reached end-of-file: the clean, expected signal that a stdio server should
 * exit (see the MCP specification's stdio transport shutdown rules), not a read failure.
 *
 * Deliberately does not extend {@see InputReadFailedException}: {@see
 * \Alcedo\Rml\McpServer\McpServer::handle()} catches that one and converts it into a
 * written error response so one malformed line does not end the server; this one must
 * propagate uncaught instead, so the driving loop (see examples/stdio.php) can tell "no
 * more input, stop looping" apart from "that one message could not be read".
 */
class EndOfInputException extends \RuntimeException
{
    // ...
}
