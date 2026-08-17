<?php

namespace Alcedo\Rml\McpServer\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Transport that reads MCP requests from a PSR-7 HTTP request body and
 * writes responses to a PSR-7 HTTP response body.
 */
class HttpTransport extends BaseTransport
{
    public function updateResponse(ResponseInterface $response): void
    {
        $this->response = $response;
    }

    /**
     * Reads and decodes the JSON-RPC request from the HTTP request body.
     *
     * @param mixed $input
     * @return Request|BatchRequest
     *
     * @throws InputReadFailedException When the request body is not valid JSON.
     * @throws \InvalidArgumentException
     */
    public function readInput(mixed $input): Request|BatchRequest
    {
        if (!($input instanceof RequestInterface)) {
            $message = 'The input must be an instance of ' . RequestInterface::class;
            $this->log($message, LogLevel::ERROR);

            throw new \InvalidArgumentException($message);
        }
        $body = json_decode($input->getBody()->getContents(), true);
        if (json_last_error()) {
            $message = 'Cannot parse request body: ' . json_last_error_msg();
            $this->log($message, LogLevel::ERROR);

            throw new InputReadFailedException($message);
        }
        $factory = new RequestFactory();

        $request = $factory->fromArray($body);
        if ($request instanceof Response && $request->isError()) {
            $message = 'Error occurred when reading the request: ' . $request->error()->message();
            $this->log($message, LogLevel::ERROR);

            throw new InputReadFailedException($message, previous: $request->error()->originalException());
        }

        return $request;
    }

    /**
     * Encodes the JSON-RPC response and writes it to the HTTP response body.
     *
     * @param Response $response The response that must be sent to the output
     * @param mixed $output
     *
     * @return int Bytes, written to output
     *
     * @throws OutputWriteFailedException When the response body is not writable, is not empty, or the write fails.
     */
    public function writeOutput(Response $response, mixed $output): int
    {
        if (!$output instanceof ResponseInterface) {
            $message = 'Output is not a valid response object';
            $this->log($message, LogLevel::ERROR);

            throw new \InvalidArgumentException($message);
        }
        $body = $output->getBody();
        if (!$body->isWritable()) {
            $message = 'Output is not writable';
            $this->log($message, LogLevel::ERROR);

            throw new OutputWriteFailedException($message);
        }
        if ($body->getSize() > 0) {
            $message = 'Output stream is not empty';
            $this->log($message, LogLevel::ERROR);

            throw new OutputWriteFailedException($message);
        }
        if ($body->isSeekable() && $body->tell()) {
            $body->rewind();
        }
        $bytes = $body->write(json_encode($response));
        $this->log(sprintf('Successfully write %d bytes', $bytes));

        return $bytes;
    }
}
