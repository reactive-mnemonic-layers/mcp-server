<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Thrown by a tool to report an execution error whose message is SAFE and
 * INTENDED for the client: `tools/call` returns it as the tool's result with
 * `isError: true`, so the model can see it and react, as MCP recommends for tool
 * execution errors.
 *
 * No other exception's message ever reaches the client. What the client gets
 * instead depends on where and what was thrown: from the tool body, a generic
 * `isError: true` result; from a hook, contract method, rate-limit check or the
 * tool's construction, an ErrorException keeps only its code, a
 * ValidationException becomes a bare INVALID_PARAMS (or INTERNAL_ERROR when the
 * server is at fault), and anything else a generic result or INTERNAL_ERROR. The
 * original is logged server-side --
 * its message may carry infrastructure details (a DSN, a hostname, an internal
 * URL) that must not leave the server. Catch such failures in the tool and
 * rethrow them as a `ToolExecutionException` with a message written for the
 * client, when the model should know what went wrong.
 */
class ToolExecutionException extends \RuntimeException
{
    // ...
}
