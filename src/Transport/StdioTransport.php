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
     * Reads all available lines from the input stream and decodes them into
     * a single request or a batch request.
     *
     * @param mixed $input
     *
     * @return Request|BatchRequest
     *
     * @throws InputReadFailedException When the input stream is invalid or no valid input was read.
     */
    public function readInput(mixed $input): Request|BatchRequest
    {
        if (!is_resource($input)) {
            throw new InputReadFailedException('Input stream is invalid');
        }

        $lines = [];
        while (($line = fgets($input)) !== false) {
            $line = trim($line, PHP_EOL);
            $json = json_decode($line, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->log('Invalid JSON: ' . json_last_error_msg(), LogLevel::ERROR, []);
            } else {
                $lines[] = $json;
            }
        }
        if ($lines) {
            $this->log('Bytes read from input: ' . strlen(json_encode($lines)), LogLevel::DEBUG, []);
            $factory = new RequestFactory();
            if (count($lines) === 1) {
                $request = $factory->fromArray($lines[0]);
            } else {
                $request = $factory->fromArray($lines);
            }

            return $request;
        }

        throw new InputReadFailedException('Input is empty');
    }

    /**
     * Encodes the JSON-RPC response and writes it to the output stream.
     *
     * @param BatchResponse|Response $response The response that must be sent to the output
     * @param mixed $output
     *
     * @return int Bytes, written to output
     *
     * @throws OutputWriteFailedException When the output stream is invalid, the response cannot be encoded, or the write fails.
     */
    public function writeOutput(Response|BatchResponse $response, mixed $output): int
    {
        if (!is_resource($output)) {
            $message = 'Output stream is invalid';
            $this->log($message, LogLevel::ERROR, []);

            throw new OutputWriteFailedException($message);
        }

        $outputToWrite = json_encode($response);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $message = 'Cannot serialize output to JSON: ' . json_last_error_msg();
            $this->log($message, LogLevel::ERROR, []);

            throw new OutputWriteFailedException($message);
        }

        $bytes = fwrite($output, $outputToWrite);
        if ($bytes === false) {
            $message = 'Cannot write to output stream';
            $this->log($message, LogLevel::ERROR, []);

            throw new OutputWriteFailedException($message);
        }

        $this->log(sprintf('Successfully write %d bytes', $bytes), LogLevel::DEBUG, []);

        return $bytes;
    }
}
