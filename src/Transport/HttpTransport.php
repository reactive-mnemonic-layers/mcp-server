<?php

namespace Alcedo\Rml\McpServer\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Alcedo\Rml\McpServer\Exception\ProcedureException;
use Alcedo\Rml\McpServer\Transport\Validation\AcceptHeaderValidator;
use Alcedo\Rml\McpServer\Transport\Validation\ContentTypeValidator;
use Alcedo\Rml\McpServer\Transport\Validation\HttpMethodValidator;
use Alcedo\Rml\McpServer\Transport\Validation\RequestValidatorInterface;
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
     * @var RequestValidatorInterface[]
     */
    private readonly array $validators;

    /**
     * @param RequestInterface $input The PSR-7 request the MCP request is read from.
     * @param ResponseInterface $output The PSR-7 response the MCP response is written to.
     * @param LoggerInterface|null $logger Optional logger used to record transport activity.
     * @param RequestValidatorInterface[]|null $validators Preconditions a request must satisfy before
     *                                                      JSON-RPC processing. Defaults to the standard
     *                                                      HTTP method, Content-Type and Accept checks.
     */
    public function __construct(
        RequestInterface $input,
        ResponseInterface $output,
        ?LoggerInterface $logger = null,
        ?array $validators = null
    ) {
        parent::__construct($input, $output, $logger);
        $this->validators = $validators ?? self::defaultValidators();
    }

    /**
     * @return RequestValidatorInterface[]
     */
    private static function defaultValidators(): array
    {
        return [
            new HttpMethodValidator(),
            new ContentTypeValidator(),
            new AcceptHeaderValidator(),
        ];
    }

    /**
     * Checks that the request satisfies every precondition required before
     * it can be handed off for JSON-RPC processing (e.g. HTTP method,
     * Content-Type, Accept).
     *
     * @throws ProcedureException When a precondition is not satisfied. The concrete exception carries
     *                            the HTTP status code that should be returned to the client.
     */
    public function validateInput(): void
    {
        try {
            foreach ($this->validators as $validator) {
                $validator->validate($this->input);
            }
            $this->log('Request is validated');
        } catch (ProcedureException $exception) {
            $this->log($exception->getMessage(), LogLevel::ERROR);

            throw $exception;
        }
    }

    /**
     * Reads and decodes the JSON-RPC request from the HTTP request body.
     *
     * @return Request|BatchRequest
     *
     * @throws InputReadFailedException When the request body is not valid JSON.
     */
    public function read(): Request|BatchRequest
    {
        $body = json_decode($this->input->getBody()->getContents(), true);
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
        $this->log('Input read successfully', context: $request->jsonSerialize());

        return $request;
    }

    /**
     * Encodes the JSON-RPC response and writes it to the HTTP response body.
     *
     * @param BatchResponse|Response $response The response that must be sent to the output
     *
     * @return int Bytes, written to output
     *
     * @throws OutputWriteFailedException When the response body is not writable, is not empty, or the write fails.
     */
    public function write(Response|BatchResponse $response): int
    {
        $body = $this->output->getBody();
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

    /**
     * When the response carries an error whose original exception is a
     * {@see ProcedureException}, updates the HTTP response with the status
     * code carried by that exception. This covers every MCP/transport-level
     * failure that carries its own intended HTTP status (e.g. an unsupported
     * HTTP method, an unsupported protocol version), regardless of the
     * JSON-RPC error code the exception ends up reported under.
     *
     * @param Response|BatchResponse $response The response to inspect.
     *
     * @return void
     */
    public function validatePostExecution(Response|BatchResponse $response): void
    {
        if ($response->isError()) {
            $originalException = $response->error()->originalException();
            if ($originalException instanceof ProcedureException) {
                $this->output = $this->output->withStatus($originalException->getHttpCode());
            }
        }
    }

    /**
     * The HTTP response the MCP response was (or will be) written to,
     * reflecting any status code {@see self::validatePostExecution()} applied.
     * Callers emitting the response (e.g. the web server entry point) must
     * use this instead of whatever response object they originally built,
     * since PSR-7 responses are immutable and {@see self::validatePostExecution()}
     * works by replacing it with a new instance carrying the updated status.
     *
     * @return ResponseInterface
     */
    public function getOutput(): ResponseInterface
    {
        return $this->output;
    }
}
