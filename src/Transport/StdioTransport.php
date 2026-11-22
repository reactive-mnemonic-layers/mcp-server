<?php

namespace Alcedo\Rml\McpServer\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Exception\BatchRequestNotSupportedException;
use Alcedo\Rml\McpServer\Exception\EndOfInputException;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Psr\Log\LogLevel;

/**
 * Transport that reads newline-delimited JSON-RPC requests from an input
 * stream and writes responses to an output stream (e.g. STDIN/STDOUT), one
 * message per line, as the MCP specification's stdio transport requires.
 *
 * Reads exactly one message per {@see self::read()} call; running a stdio
 * server for its whole lifetime means calling {@see
 * \Alcedo\Rml\McpServer\McpServer::handle()} repeatedly until {@see
 * self::read()} signals end-of-file by throwing {@see EndOfInputException}
 * — see {@see \Alcedo\Rml\McpServer\McpServer::serve()}, which does exactly
 * that.
 *
 * Assumes the input stream is in blocking mode (the default, and the only
 * mode a real subprocess's STDIN is ever opened in): {@see self::read()}
 * treats `fgets()` returning `false` as end-of-file. A non-blocking stream,
 * where `false` can also mean "no data available yet", is not supported.
 */
class StdioTransport extends BaseTransport
{
    /**
     * @var RequestFactory|null Lazily built, then reused across every {@see self::read()}
     *                          call, since a long-running stdio server's read loop makes
     *                          this call far more often than the other transports do.
     */
    private ?RequestFactory $requestFactory = null;

    /**
     * Ensures the input is a readable stream resource.
     *
     * @return void
     *
     * @throws \Alcedo\Rml\JsonRpc\Exception\ErrorException If the input is not a readable stream.
     */
    public function validateInput(): void
    {
        $message = '';
        if (!is_resource($this->input)) {
            $message = 'The input stream must be of type resource';
        } else {
            $meta = stream_get_meta_data($this->input);
            $readableModes = '/(r|w\+|a\+|x\+|c\+)/';
            if (!preg_match($readableModes, $meta['mode'])) {
                $message = 'The input is not readable';
            }
        }

        if ($message) {
            $this->log($message, LogLevel::ERROR);

            throw ErrorException::fromErrorCode(ErrorCodes::INTERNAL_ERROR, data: [
                'message' => $message,
            ]);
        }
    }

    /**
     * Reads and decodes exactly one newline-delimited JSON-RPC message from the input
     * stream, skipping any blank lines in between.
     *
     * @return Request
     *
     * @throws EndOfInputException When the input stream has reached end-of-file. The
     *                              clean, expected signal to stop calling {@see
     *                              \Alcedo\Rml\McpServer\McpServer::handle()} in a loop
     *                              (see examples/stdio.php), not a failure.
     * @throws InputReadFailedException When the input stream is invalid, or the line read
     *                                   is not valid JSON.
     * @throws BatchRequestNotSupportedException When the line is a JSON-RPC batch; the MCP
     *                                            specification's stdio transport carries
     *                                            exactly one message per line.
     */
    public function read(): Request
    {
        if (!is_resource($this->input)) {
            throw new InputReadFailedException('Input stream is invalid');
        }

        $line = $this->readNonBlankLine();

        $json = json_decode($line, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $message = 'Invalid JSON: ' . json_last_error_msg();
            $this->log($message, LogLevel::ERROR);

            throw new InputReadFailedException($message);
        }

        $request = ($this->requestFactory ??= new RequestFactory())->fromArray($json);

        if ($request instanceof BatchRequest) {
            $message = 'Batch request rejected: the stdio transport carries one message per line';
            $this->log($message, LogLevel::ERROR);

            throw BatchRequestNotSupportedException::create('line');
        }

        if ($request instanceof Response && $request->isError()) {
            $message = 'Error occurred when reading the request: ' . $request->error()->message();
            $this->log($message, LogLevel::ERROR);

            throw new InputReadFailedException($message, previous: $request->error()->originalException());
        }

        $this->log('Bytes read from input: ' . strlen($line), LogLevel::DEBUG);
        $this->log('Input read successfully', context: $request->jsonSerialize());

        return $request;
    }

    /**
     * Reads lines from the input stream, skipping any that are blank once trimmed, until
     * either a non-blank line is found or the stream reaches end-of-file.
     *
     * @return string The first non-blank line read, with its trailing newline removed.
     *
     * @throws EndOfInputException When the input stream reaches end-of-file before a
     *                              non-blank line is found.
     */
    private function readNonBlankLine(): string
    {
        while (($line = fgets($this->input)) !== false) {
            $line = trim($line);
            if ($line !== '') {
                return $line;
            }
        }

        $this->log('Input stream reached end-of-file', LogLevel::DEBUG);

        throw new EndOfInputException('Input stream reached end-of-file');
    }

    /**
     * Encodes the JSON-RPC response and writes it, followed by a newline, to the output
     * stream, so it is correctly delimited from whichever response is written next. Always
     * a plain "\n", not the platform-dependent `PHP_EOL` ("\r\n" on Windows): the delimiter
     * is part of the wire format every client parses, not platform-dependent local output.
     *
     * @param BatchResponse|Response $response The response that must be sent to the output
     *
     * @return int Bytes, written to output
     *
     * @throws OutputWriteFailedException When the output stream is invalid, the response cannot be encoded, or the write fails.
     */
    public function write(Response|BatchResponse $response): int
    {
        if (!is_resource($this->output)) {
            $message = 'Output stream is invalid';
            $this->log($message, LogLevel::ERROR, []);

            throw new OutputWriteFailedException($message);
        }

        $encoded = json_encode($response);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $message = 'Cannot serialize output to JSON: ' . json_last_error_msg();
            $this->log($message, LogLevel::ERROR, []);

            throw new OutputWriteFailedException($message);
        }

        $bytes = fwrite($this->output, $encoded . "\n");
        if ($bytes === false) {
            $message = 'Cannot write to output stream';
            $this->log($message, LogLevel::ERROR, []);

            throw new OutputWriteFailedException($message);
        }

        $this->log(sprintf('Successfully write %d bytes', $bytes), LogLevel::DEBUG, []);

        return $bytes;
    }
}
