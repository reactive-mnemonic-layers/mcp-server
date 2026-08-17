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

/**
 * Transport that reads newline-delimited JSON-RPC requests from an input
 * stream and writes responses to an output stream (e.g. STDIN/STDOUT).
 */
class StdioTransport extends BaseTransport
{
    /**
     * Creates a new STDIO transport.
     *
     * @param resource $inputStream Readable stream resource the JSON-RPC request is read from.
     * @param resource $outputStream Writable stream resource the JSON-RPC response is written to.
     * @param LoggerInterface|null $logger Optional logger used to record transport activity.
     */
    public function __construct(
        private $inputStream,
        private $outputStream,
        ?LoggerInterface $logger = null
    )
    {
        parent::__construct($logger);
    }

    /**
     * Reads all available lines from the input stream and decodes them into
     * a single request or a batch request.
     *
     * @return Request|BatchRequest
     *
     * @throws InputReadFailedException When the input stream is invalid or no valid input was read.
     */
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

    /**
     * Encodes the JSON-RPC response and writes it to the output stream.
     *
     * @param Response|BatchResponse $response The response that must be sent to the output
     *
     * @return int Bytes, written to output
     *
     * @throws OutputWriteFailedException When the output stream is invalid, the response cannot be encoded, or the write fails.
     */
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
