<?php

namespace Alcedo\Rml\McpServer\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

class StdioTransport extends BaseTransport
{
    public function __construct(
        private $inputStream,
        private $outputStream,
        LoggerInterface $logger
    )
    {
        parent::__construct($logger);
    }

    public function readInput(): Request|BatchRequest
    {
        if (!is_resource($this->inputStream)) {
            throw new InputReadFailedException('Input stream is invalid');
        }

        $input = [];
        while (($line = fgets($this->inputStream)) !== false) {
            $line = trim($line, PHP_EOL);
            $json = json_decode($line, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->log('Invalid JSON: ' . json_last_error_msg(), LogLevel::ERROR);
            } else {
                $input[] = $json;
            }
        }
        if ($input) {
            $this->log('Bytes read from input: ' . strlen(json_encode($input)));
            $factory = new RequestFactory();
            if (count($input) === 1) {
                $request = $factory->fromArray($input[0]);
            } else {
                $request = $factory->fromArray($input);
            }

            return $request;
        }

        throw new InputReadFailedException('Input is empty');
    }

    public function writeOutput(Response|BatchResponse $response): int
    {
        if (!is_resource($this->outputStream)) {
            $message = 'Output stream is invalid';
            $this->log($message, LogLevel::ERROR);

            throw new OutputWriteFailedException($message);
        }

        $outputToWrite = json_encode($response);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $message = 'Cannot serialize output to JSON: ' . json_last_error_msg();
            $this->log($message, LogLevel::ERROR);

            throw new OutputWriteFailedException($message);
        }

        $bytes = fwrite($this->outputStream, $outputToWrite);
        if ($bytes === false) {
            $message = 'Cannot write to output stream';
            $this->log($message, LogLevel::ERROR);

            throw new OutputWriteFailedException($message);
        }

        $this->log(sprintf('Successfully write %d bytes', $bytes));

        return $bytes;
    }
}
