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

class HttpTransport extends BaseTransport
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly ResponseInterface $response,
        LoggerInterface $logger
    ) {
        parent::__construct($logger);
    }
    public function readInput(): Request|BatchRequest
    {
        $body = json_decode($this->request->getBody()->getContents(), true);
        if (json_last_error()) {
            $message = 'Cannot parse request body: ' . json_last_error_msg();
            $this->log($message, LogLevel::ERROR);

            throw new InputReadFailedException($message);
        }
        $factory = new RequestFactory();

        return $factory->fromArray($body);
    }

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
