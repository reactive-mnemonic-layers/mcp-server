<?php

namespace Alcedo\Rml\McpServer\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\ProgressTransport;
use Alcedo\Rml\McpServer\Contract\StreamingTransport;
use Alcedo\Rml\McpServer\Contract\ToolCallValidator;
use Alcedo\Rml\McpServer\Exception\BatchRequestNotSupportedException;
use Alcedo\Rml\McpServer\Exception\HeaderMismatchException;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\InvalidRequestException;
use Alcedo\Rml\McpServer\Exception\NotAcceptableException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Alcedo\Rml\McpServer\Exception\ProcedureException;
use Alcedo\Rml\McpServer\McpErrorCodes;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Progress\ToolRun;
use Alcedo\Rml\McpServer\Subscription\Subscription;
use Alcedo\Rml\McpServer\Transport\Validation\AcceptHeaderValidator;
use Alcedo\Rml\McpServer\Transport\Validation\ContentTypeValidator;
use Alcedo\Rml\McpServer\Transport\Validation\HttpMethodValidator;
use Alcedo\Rml\McpServer\Transport\Validation\MirroredHeader;
use Alcedo\Rml\McpServer\Transport\Validation\OriginHeaderValidator;
use Alcedo\Rml\McpServer\Transport\Validation\RequestValidatorInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Transport that reads MCP requests from a PSR-7 HTTP request body and
 * writes responses to a PSR-7 HTTP response body. The response to
 * "subscriptions/listen", and to a tool that reports progress, gets a body that produces
 * Server-Sent Events while it is read (see {@see EventStream}).
 */
class HttpTransport extends BaseTransport implements StreamingTransport, ProgressTransport, ToolCallValidator
{
    private const string HEADER_PROTOCOL_VERSION = 'MCP-Protocol-Version';

    private const string HEADER_METHOD = 'Mcp-Method';

    private const string HEADER_NAME = 'Mcp-Name';

    /**
     * The JSON-RPC methods whose request metadata header set includes
     * `Mcp-Name`, mirroring `params.name` (tools/call, prompts/get) or
     * `params.uri` (resources/read).
     */
    private const array METHODS_REQUIRING_NAME_HEADER = ['tools/call', 'resources/read', 'prompts/get'];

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
     *                                                      Origin, HTTP method, Content-Type and Accept
     *                                                      checks. A list replaces all of them: without an
     *                                                      OriginHeaderValidator in it, nothing stops DNS
     *                                                      rebinding.
     * @param int $keepAliveMs After how long without an event a comment is sent on an event
     *                         stream, so that nothing on the way closes it as idle.
     *
     * @throws \InvalidArgumentException If $keepAliveMs is not positive.
     */
    public function __construct(
        RequestInterface $input,
        ResponseInterface $output,
        ?LoggerInterface $logger = null,
        ?array $validators = null,
        private readonly int $keepAliveMs = 15_000
    ) {
        if ($keepAliveMs < 1) {
            throw new \InvalidArgumentException('The keep-alive interval must be positive');
        }
        parent::__construct($input, $output, $logger);
        $this->validators = $validators ?? self::defaultValidators();
    }

    /**
     * @return RequestValidatorInterface[]
     */
    private static function defaultValidators(): array
    {
        return [
            new OriginHeaderValidator(),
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
     * @return Request
     *
     * @throws InputReadFailedException When the request body is not valid JSON.
     * @throws BatchRequestNotSupportedException When the request body is a JSON-RPC batch;
     *                                           the Streamable HTTP transport removed batching.
     * @throws InvalidRequestException When the body is JSON but not a valid JSON-RPC request.
     */
    public function read(): Request
    {
        $body = json_decode($this->input->getBody()->getContents(), true);
        if (json_last_error()) {
            $message = 'Cannot parse request body: ' . json_last_error_msg();
            $this->log($message, LogLevel::ERROR);

            throw new InputReadFailedException($message);
        }

        $request = $this->createRequest($body, 'HTTP POST');
        $this->log('Input read successfully', context: $request->jsonSerialize());

        return $request;
    }

    /**
     * Validates that the request carries a well-formed `_meta` bag (see
     * {@see BaseTransport::validatePreExecution()}), then that its
     * Streamable HTTP request-metadata headers (`MCP-Protocol-Version`,
     * `Mcp-Method`, `Mcp-Name`) are present and match the corresponding
     * values in the request body, as the MCP specification's Server
     * Validation rules require. The specification defines no header requirements for
     * notifications, so there a header is only compared when both sides are present.
     *
     * @param Request|BatchRequest $request The request to validate. Always a {@see Request}
     *                                      in practice: {@see self::read()} rejects batches.
     *
     * @return void
     *
     * @throws HeaderMismatchException If a required header is missing, or does not match
     *                                  the corresponding request body value.
     */
    public function validatePreExecution(Request|BatchRequest $request): void
    {
        parent::validatePreExecution($request);

        if ($request instanceof BatchRequest) {
            return;
        }

        $this->validateProtocolVersionHeader($request);
        $this->validateMethodHeader($request);
        $this->validateNameHeader($request);
    }

    /**
     * @param Request $request The request whose `MCP-Protocol-Version` header is checked.
     *
     * @return void
     *
     * @throws HeaderMismatchException If the header is missing, or does not match the
     *                                  request body's `_meta` protocol version.
     */
    private function validateProtocolVersionHeader(Request $request): void
    {
        $header = self::HEADER_PROTOCOL_VERSION;
        $headerValue = $this->input->getHeaderLine($header);
        $bodyValue = (string) ($request->params()['_meta']['io.modelcontextprotocol/protocolVersion'] ?? '');
        if ($this->isMcpNotification($request) && ($headerValue === '' || $bodyValue === '')) {
            return;
        }

        if ($headerValue === '') {
            throw HeaderMismatchException::forMissingHeader($header);
        }

        if ($headerValue !== $bodyValue) {
            throw HeaderMismatchException::forMismatch($header, $headerValue, $bodyValue);
        }
    }

    /**
     * @param Request $request The request whose `Mcp-Method` header is checked.
     *
     * @return void
     *
     * @throws HeaderMismatchException If the header is missing, or does not match the
     *                                  request body's JSON-RPC method.
     */
    private function validateMethodHeader(Request $request): void
    {
        $header = self::HEADER_METHOD;
        $headerValue = $this->input->getHeaderLine($header);
        if ($headerValue === '' && $this->isMcpNotification($request)) {
            return;
        }

        if ($headerValue === '') {
            throw HeaderMismatchException::forMissingHeader($header);
        }

        if ($headerValue !== $request->method()) {
            throw HeaderMismatchException::forMismatch($header, $headerValue, $request->method());
        }
    }

    /**
     * @param Request $request The request whose `Mcp-Name` header is checked, when its
     *                          method requires one.
     *
     * @return void
     *
     * @throws HeaderMismatchException If the header is required but missing, or does not
     *                                  match the request body's `name`/`uri` parameter.
     */
    private function validateNameHeader(Request $request): void
    {
        if (!in_array($request->method(), self::METHODS_REQUIRING_NAME_HEADER, true)) {
            return;
        }

        $header = self::HEADER_NAME;
        $headerValue = $this->singleHeaderValue($header);
        if ($headerValue === '') {
            throw HeaderMismatchException::forMissingHeader($header);
        }

        $params = $request->params();
        $bodyValue = $params[$request->method() === 'resources/read' ? 'uri' : 'name'] ?? null;
        $headerValue = MirroredHeader::decode($header, $headerValue);
        // Only a string can match. Anything else could still reach the procedure as a name
        // that differs from the header: PHP turns true into "1", and a parameter sent under
        // the key "0" is bound by its position.
        if ($headerValue !== $bodyValue) {
            throw HeaderMismatchException::forMismatch(
                $header,
                $headerValue,
                is_string($bodyValue) ? $bodyValue : (string) json_encode($bodyValue)
            );
        }
    }

    /**
     * Checks the `Mcp-Param-*` headers of a "tools/call" request: a client has to repeat
     * every parameter whose schema has an `x-mcp-header` annotation in one. A parameter
     * that is absent or null must not have a header, since whatever routed the request by
     * it would have acted on a value the tool never gets.
     *
     * @param array $arguments The arguments of the call, as received.
     * @param array $inputSchema The tool's input schema.
     *
     * @return void
     *
     * @throws HeaderMismatchException If a header is missing, malformed, unexpected or
     *                                  different from its parameter.
     */
    public function validateToolCall(array $arguments, array $inputSchema): void
    {
        $parameters = MirroredHeader::annotatedParameters($inputSchema);
        if ($parameters !== [] && array_any(array_keys($arguments), static fn (int|string $key): bool => is_int($key))) {
            // PHP binds these by position, so they could set a parameter without its header.
            throw HeaderMismatchException::forUnnamedArguments();
        }

        foreach ($parameters as [$header, $path]) {
            $value = $arguments;
            foreach ($path as $name) {
                $value = is_array($value) ? ($value[$name] ?? null) : null;
            }

            $hasHeader = $this->input->hasHeader($header);
            if ($value === null) {
                if ($hasHeader) {
                    throw HeaderMismatchException::forUnexpectedHeader($header);
                }
                continue;
            }
            if (!$hasHeader) {
                throw HeaderMismatchException::forMissingHeader($header);
            }
            $headerValue = MirroredHeader::decode($header, $this->singleHeaderValue($header));
            if (!MirroredHeader::matches($headerValue, $value)) {
                throw HeaderMismatchException::forMismatch(
                    $header,
                    $headerValue,
                    is_string($value) ? $value : (string) json_encode($value)
                );
            }
        }
    }

    /**
     * Reads a header that repeats a value of the body. If it is sent twice, whatever routed the
     * request may have read only one of them, while PSR-7 joins them to a value that the body can
     * repeat. This only helps if the request still has them apart: getallheaders(), for example,
     * has joined them already, and a comma alone is valid in a value.
     *
     * @param string $header The name of the header.
     *
     * @return string Its value, or an empty string without one.
     *
     * @throws HeaderMismatchException If it is sent more than once.
     */
    private function singleHeaderValue(string $header): string
    {
        $values = $this->input->getHeader($header);
        if (count($values) > 1) {
            throw HeaderMismatchException::forMalformedValue($header);
        }

        return $values[0] ?? '';
    }

    /**
     * Encodes the JSON-RPC response and writes it to the HTTP response body.
     *
     * @param BatchResponse|Response $response The response that must be sent to the output
     *
     * @return int Bytes, written to output
     *
     * @throws OutputWriteFailedException When the response body is not writable, is not empty, the response
     *                                    cannot be encoded, or the write fails.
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
        $bytes = $body->write($this->encodeResponse($response));
        $this->log(sprintf('Successfully write %d bytes', $bytes));

        return $bytes;
    }

    /**
     * Makes the HTTP response an event stream that carries the subscription. Nothing is
     * sent yet: the events are produced while the body of {@see self::getOutput()} is read.
     *
     * @param Subscription $subscription The subscription, already opened.
     *
     * @return void
     *
     * @throws NotAcceptableException If the client does not accept an event stream.
     */
    public function stream(Subscription $subscription): void
    {
        new AcceptHeaderValidator(['text/event-stream'])->validate($this->input);

        $this->openEventStream($subscription);
        $this->log('Subscription opened');
    }

    /**
     * @return bool Whether the client accepts an event stream. If not, it gets the result alone.
     */
    public function acceptsProgress(): bool
    {
        // Exactly, unlike the request validation: a client that gets an event stream it refused,
        // with "q=0", cannot read the response at all.
        $accept = $this->input->getHeaderLine('Accept');
        if (trim($accept) === '') {
            return true;
        }

        // The most specific range that matches decides.
        $specificity = 0;
        $quality = 0.0;
        foreach (explode(',', $accept) as $range) {
            $parameters = explode(';', $range);
            $matches = match (strtolower(trim(array_shift($parameters)))) {
                'text/event-stream' => 3,
                'text/*' => 2,
                '*/*' => 1,
                default => 0,
            };
            if ($matches <= $specificity) {
                continue;
            }

            $specificity = $matches;
            $quality = 1.0;
            foreach ($parameters as $parameter) {
                [$key, $value] = array_map(trim(...), explode('=', $parameter, 2)) + [1 => ''];
                if (strtolower($key) === 'q') {
                    // A malformed weight counts as a refusal.
                    $quality = is_numeric($value) ? (float) $value : 0.0;
                }
            }
        }

        return $quality > 0;
    }

    /**
     * Makes the HTTP response an event stream that carries the reports of the tool and the
     * response. The tool goes on while the body of {@see self::getOutput()} is read.
     *
     * @param ToolRun $run The tool, paused at its first report.
     *
     * @return void
     */
    public function sendProgress(ToolRun $run): void
    {
        $this->openEventStream($run);
        $this->log('Event stream opened for a tool that reports progress');
    }

    /**
     * @param Subscription|ToolRun $source Where the messages come from.
     *
     * @return void
     */
    private function openEventStream(Subscription|ToolRun $source): void
    {
        // By default PHP stops the script when it finds the client gone, without the
        // source releasing what it holds. The stream notices and ends instead.
        ignore_user_abort(true);

        // A copy, because this transport keeps the stream: with a reference back, it would not be
        // destroyed, and the source not stopped, when the response is dropped.
        $encoder = clone $this;
        $this->output = $this->output
            ->withStatus(200)
            ->withoutHeader('Content-Length')
            ->withHeader('Content-Type', 'text/event-stream')
            ->withHeader('Cache-Control', 'no-cache')
            // Keeps reverse proxies such as nginx from holding events back.
            ->withHeader('X-Accel-Buffering', 'no')
            ->withBody(new EventStream(
                $source,
                static fn (Notification|Response $message): ?string => $message instanceof Response
                    ? $encoder->encodeResponse($message)
                    : $encoder->encodeNotification($message),
                $this->keepAliveMs
            ));
    }

    /**
     * Does nothing: over HTTP, a client cancels a subscription by closing its stream, and
     * this transport only knows the request it was created for.
     *
     * @param int|string $requestId Not used.
     *
     * @return void
     */
    public function cancel(int|string $requestId): void
    {
        // ...
    }

    /**
     * Updates the HTTP response's status code to match the outcome of the
     * request, per the MCP specification:
     *
     * - A notification (no `id`, so no body is ever written for it) gets
     *   `202 Accepted`, unless it was rejected before execution: then it gets the
     *   status of the rejection, or `400 Bad Request`. Only such a rejection has the
     *   exception it was raised as for an original exception; what went wrong while
     *   running an accepted notification does not change the status.
     * - An error whose original exception is a {@see ProcedureException}
     *   gets that exception's own HTTP status (e.g. an unsupported HTTP
     *   method, an unsupported content type, a header mismatch) —
     *   regardless of the JSON-RPC error code it ends up reported under.
     * - An error reporting the standard "Method not found" JSON-RPC code
     *   gets `404 Not Found`, distinguishing an unknown RPC method from a
     *   `404` returned by an unrelated server at the same path.
     * - Any other error raised before execution, i.e. whose original exception is an
     *   {@see ErrorException}, gets `400 Bad Request`: a body that is not valid JSON, or
     *   a request without the required `_meta` entries. An {@see ErrorException} raised
     *   by a procedure is not kept as the original exception, so it does not count.
     * - An error reporting {@see McpErrorCodes::UNSUPPORTED_PROTOCOL} (raised by
     *   "server/discover"), {@see McpErrorCodes::HEADER_MISMATCH} (raised by
     *   "tools/call") or {@see McpErrorCodes::MISSING_REQUIRED_CLIENT_CAPABILITY} (raised by
     *   "tools/call" and "resources/read") gets `400 Bad Request`.
     *
     * @param Response|BatchResponse $response The response to inspect.
     *
     * @return void
     */
    public function validatePostExecution(Response|BatchResponse $response): void
    {
        if (!$response instanceof Response) {
            return;
        }

        if ($response->isNotification()) {
            $rejection = $response->error()?->originalException();
            $this->output = $this->output->withStatus(match (true) {
                $rejection instanceof ProcedureException => $rejection->getHttpCode(),
                $rejection instanceof ErrorException,
                $response->error()?->code() === McpErrorCodes::HEADER_MISMATCH->value => 400,
                default => 202,
            });

            return;
        }

        if (!$response->isError()) {
            return;
        }

        $error = $response->error();
        $originalException = $error->originalException();
        if ($originalException instanceof ProcedureException) {
            $this->output = $this->output->withStatus($originalException->getHttpCode());
        } elseif ($error->code() === ErrorCodes::METHOD_NOT_FOUND->value) {
            $this->output = $this->output->withStatus(404);
        } elseif ($originalException instanceof ErrorException) {
            $this->output = $this->output->withStatus(400);
        } elseif (in_array(
            $error->code(),
            [
                McpErrorCodes::UNSUPPORTED_PROTOCOL->value,
                McpErrorCodes::HEADER_MISMATCH->value,
                McpErrorCodes::MISSING_REQUIRED_CLIENT_CAPABILITY->value,
            ],
            true
        )) {
            // Raised by a procedure as an ErrorException, which the JSON-RPC server does
            // not keep as the original exception, so the status is derived from the code:
            // the MCP specification answers all of them over HTTP with 400 Bad Request.
            $this->output = $this->output->withStatus(400);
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
