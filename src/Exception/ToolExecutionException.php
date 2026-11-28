<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Thrown by a tool to report an execution error whose message is SAFE and
 * INTENDED for the client: `tools/call` returns it as the tool's result with
 * `isError: true`, so the model can see it and react, as MCP recommends for tool
 * execution errors.
 *
 * Any other exception a tool -- its body, its hooks or contract methods, or one
 * of its dependencies -- throws (this package's ErrorException and
 * ValidationException included) is reported to the client only as a generic
 * error, with the original logged server-side --
 * its message may carry infrastructure details (a DSN, a hostname, an internal
 * URL) that must not leave the server. Catch such failures in the tool and
 * rethrow them as a `ToolExecutionException` with a message written for the
 * client, when the model should know what went wrong.
 */
class ToolExecutionException extends \RuntimeException
{
    // ...
}
