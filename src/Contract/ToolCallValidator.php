<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Exception\HeaderMismatchException;

/**
 * A transport that has to check a "tools/call" request against the input schema of the
 * tool, which is only known once the tool was looked up. HTTP needs it: a schema can have
 * clients repeat arguments in headers, and the two must match.
 */
interface ToolCallValidator
{
    /**
     * Checks the current request. Called before the tool runs.
     *
     * @param array $arguments The arguments of the call, as received.
     * @param array $inputSchema The tool's input schema, or an empty array if it has none.
     *
     * @return void
     *
     * @throws HeaderMismatchException If the headers do not match the arguments.
     */
    public function validateToolCall(array $arguments, array $inputSchema): void;
}
