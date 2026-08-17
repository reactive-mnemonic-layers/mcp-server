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
    /**
     * Creates a new HTTP transport.
     *
     * @param RequestInterface $request The PSR-7 request whose body carries the JSON-RPC payload.
     * @param ResponseInterface $response The PSR-7 response whose body will receive the JSON-RPC payload.
     * @param LoggerInterface?null $logger Optional logger used to record transport activity.
     */
    public function __construct(
        private readonly RequestInterface $request,
        private ResponseInterface $response,
        ?LoggerInterface $logger = null
    ) {
        parent::__construct($logger);
    }

    public function updateResponse(ResponseInterface $response): void
    {
        $this->response = $response;
    }

    /**
     * Reads and decodes the JSON-RPC request from the HTTP request body.
     *
     * @return Request|BatchRequest
     *
     * @throws InputReadFailedException When the request body is not valid JSON.
     */
    public function readInput(): Request|BatchRequest
    {
        $body = json_decode($this->request->getBody()->getContents(), true);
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
     * @param Response|BatchResponse $response The response that must be sent to the output
     *
     * @return int Bytes, written to output
     *
     * @throws OutputWriteFailedException When the response body is not writable, is not empty, or the write fails.
     */
    public function writeOutput(Response|BatchResponse $response): int
    {
        $body = $this->response->getBody();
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
        $output = json_encode($response);
        $bytes = $body->write($output);
        $this->log(sprintf('Successfully write %d bytes', $bytes));

        return $bytes;
    }
}
