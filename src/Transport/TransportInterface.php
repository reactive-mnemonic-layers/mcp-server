<?php

namespace Alcedo\Rml\McpServer\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;

/**
 * Defines the contract for reading MCP JSON-RPC requests from, and writing
 * responses to, a transport-specific channel (e.g. STDIO, HTTP).
 */
interface TransportInterface
{
    /**
     * Read the input and transform it to request or batch request
     *
     * @param mixed $input
     * @return Request|BatchRequest
     *
     * @throws InputReadFailedException When the input cannot be read
     */
    public function readInput(mixed $input): Request|BatchRequest;

    /**
     * Write the response of the called MCP procedure to the output
     *
     * @param BatchResponse|Response $response The response that must be sent to the output
     * @param mixed $output
     *
     * @return int Bytes, written to output
     *
     * @throws OutputWriteFailedException The output can't be written
     */
    public function writeOutput(Response|BatchResponse $response, mixed $output): int;
}
