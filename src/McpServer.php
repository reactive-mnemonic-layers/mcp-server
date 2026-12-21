<?php

namespace Alcedo\Rml\McpServer;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Error;
use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\JsonRpc\Server as RpcServer;
use Alcedo\Rml\McpServer\Contract\ProgressTransport;
use Alcedo\Rml\McpServer\Contract\StreamingTransport;
use Alcedo\Rml\McpServer\Contract\ToolCallValidator;
use Alcedo\Rml\McpServer\Contract\Transport;
use Alcedo\Rml\McpServer\Exception\EndOfInputException;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\InvalidRequestException;
use Alcedo\Rml\McpServer\Exception\ProcedureException;
use Alcedo\Rml\McpServer\Exception\UnsupportedProtocolVersionError;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Progress\ToolRun;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Subscription\Subscription;
use Alcedo\Rml\McpServer\Transport\BaseTransport;

/**
 * Entry point that wires a transport, the MCP procedures and the
 * underlying JSON-RPC server together to handle a single MCP request.
 */
class McpServer
{
    /**
     * @var Transport|null The transport used to read requests and write responses, once set.
     */
    private ?Transport $transport = null;

    /**
     * @var RpcServer The underlying JSON-RPC server executing the MCP procedures.
     */
    private RpcServer $rpcServer;

    /**
     * @var bool Whether to expose the underlying exception as error data on failed responses.
     */
    private bool $debug = false;

    /**
     * Constructor method.
     *
     * @param McpProtocol $mcpProtocol The MCP procedures exposed by this server.
     * @param RequestFactory $factory A factory used to build JSON-RPC requests.
     */
    public function __construct(private readonly McpProtocol $mcpProtocol, RequestFactory $factory)
    {
        $this->rpcServer = new RpcServer($factory, $this->mcpProtocol);
    }

    /**
     * Sets the transport used to read requests from, and write responses
     * to, when handling a request.
     *
     * @param Transport $transport The transport to use.
     *
     * @return self
     */
    public function withTransport(Transport $transport): self
    {
        $this->transport = $transport;

        return $this;
    }

    /**
     * Enables development mode, in which a failed response carries the
     * originating exception as its error data.
     *
     * @return self
     */
    public function inDevMode(): self
    {
        $this->debug = true;

        return $this;
    }

    /**
     * Reads a JSON-RPC request from the configured transport, executes it
     * against the MCP procedures for the given server, and writes the
     * response back to the transport unless the request was a notification.
     *
     * A failure while validating or reading the request (e.g. an
     * unsupported HTTP method, a missing Content-Type, malformed JSON, a
     * request missing its `_meta` bag, an unsupported protocol version) is converted into a proper error
     * response — written to the transport like any other response, and
     * still run through {@see Transport::validatePostExecution()} so a
     * transport that reports an HTTP status for the underlying exception
     * (see {@see \Alcedo\Rml\McpServer\Transport\HttpTransport}) gets the
     * chance to do so — instead of propagating out of this method uncaught.
     *
     * A "subscriptions/listen" request is not answered here: the subscription is handed to
     * the transport, which keeps sending its messages (see {@see StreamingTransport}).
     *
     * Neither is a "tools/call" whose tool has reported progress: the transport sends the
     * reports and then the response (see {@see ProgressTransport}).
     *
     * @param Server $server The server to handle the request for.
     *
     * @return Response|BatchResponse The response produced by the JSON-RPC server. For a
     *                                subscription, the one that will be sent if the server
     *                                ends it. For a tool that is still running, as over HTTP
     *                                after it has reported progress, its result is a
     *                                {@see ToolRun}.
     *
     * @throws \RuntimeException If no transport has been set.
     */
    public function handle(Server $server): BatchResponse|Response
    {
        if (!$this->transport) {
            throw new \RuntimeException('No server transport set');
        }

        $this->mcpProtocol->init($server, $this->transport instanceof StreamingTransport);
        $rpcRequest = null;
        try {
            $this->transport->validateInput();
            $rpcRequest = $this->transport->read();
            $this->transport->validatePreExecution($rpcRequest);
            $this->assertProtocolVersionIsSupported($rpcRequest, $server);
        } catch (InputReadFailedException $exception) {
            return $this->writeErrorResponse(
                ErrorException::fromErrorCode(ErrorCodes::PARSE_ERROR, $exception),
                $rpcRequest
            );
        } catch (ProcedureException|ErrorException $exception) {
            return $this->writeErrorResponse($exception, $rpcRequest);
        }

        $this->cancelSubscription($rpcRequest);
        // Both right before the execution: in an asynchronous host, reading the request may wait,
        // and another request may set and reset them meanwhile.
        $this->mcpProtocol->setToolCallValidator(
            $this->transport instanceof ToolCallValidator ? $this->transport : null
        );
        // A notification gets no answer, so nothing may come before it either.
        $this->mcpProtocol->setProgressTransport(
            $this->transport instanceof ProgressTransport
                && $rpcRequest instanceof Request
                && !$rpcRequest->isNotification() ? $this->transport : null
        );
        try {
            $rpcResponse = $this->withAllowedErrorCodes($this->rpcServer->execute($rpcRequest));
        } finally {
            // A tool that is still running must not keep the transport, see respondTo().
            $this->mcpProtocol->setProgressTransport(null);
            $this->mcpProtocol->setToolCallValidator(null);
        }
        $result = $rpcResponse instanceof Response ? $rpcResponse->result() : null;
        if ($result instanceof Subscription) {
            return $this->openSubscription($result, $rpcResponse, $rpcRequest);
        }
        if ($result instanceof ToolRun && $this->transport instanceof ProgressTransport) {
            $responder = clone $this;
            $responder->transport = null;
            $result->respondWith(
                static fn (\Closure $outcome): Response => $responder->respondTo($rpcRequest, $outcome)
            );
            $this->transport->sendProgress($result);

            return $result->response() ?? $rpcResponse;
        }

        $this->transport->validatePostExecution($rpcResponse);
        if ($this->debug && $rpcResponse->isError()) {
            $rpcResponse->error()->useExceptionAsData();
        }
        if (!$rpcResponse->isNotification()) {
            $this->transport->write($rpcResponse);
        }

        return $rpcResponse;
    }

    /**
     * Runs {@see self::handle()} in a loop for the lifetime of a persistent-connection
     * transport (e.g. {@see \Alcedo\Rml\McpServer\Transport\StdioTransport}), stopping
     * cleanly once {@see EndOfInputException} signals there is no more input — the
     * expected way such a transport's stream ends, not a failure. Any other exception
     * (e.g. the output stream itself failing, which means every subsequent write would
     * fail the same way) is deliberately left to propagate out of this method, ending
     * the loop rather than retrying forever against a channel that cannot recover.
     *
     * Not meaningful for a one-shot transport (e.g. {@see
     * \Alcedo\Rml\McpServer\Transport\HttpTransport}, where a single HTTP request is
     * the entire lifetime of the exchange): call {@see self::handle()} directly there.
     *
     * @param Server $server The server to handle every request for.
     *
     * @return void
     *
     * @throws \RuntimeException If no transport has been set.
     */
    public function serve(Server $server): void
    {
        while (true) {
            try {
                $this->handle($server);
            } catch (EndOfInputException) {
                return;
            }
        }
    }

    /**
     * Rejects a message that asks for a protocol version the server does not support,
     * before any procedure runs. The specification requires this for every method, not
     * only "server/discover": each request stands on its own, and a client need not call
     * "server/discover" first.
     *
     * A message without a version is let through: whether one is required is up to the
     * transport (see {@see Transport::validatePreExecution()}), and it is not for a
     * notification.
     *
     * A batch, which only a custom transport can return, is rejected as a whole, as it is
     * when one of its messages lacks `_meta`. MCP itself has no batches.
     *
     * @param Request|BatchRequest $request The message about to be executed.
     * @param Server $server The server it is executed for.
     *
     * @return void
     *
     * @throws UnsupportedProtocolVersionError If the requested version is not supported.
     */
    private function assertProtocolVersionIsSupported(Request|BatchRequest $request, Server $server): void
    {
        foreach ($request instanceof BatchRequest ? $request : [$request] as $message) {
            $version = $message instanceof Request
                ? $message->params()['_meta']['io.modelcontextprotocol/protocolVersion'] ?? null
                : null;
            if (is_string($version) && !$server->supportsVersion($version)) {
                throw UnsupportedProtocolVersionError::requestedVersionNotSupported(
                    $server->supportedVersions(),
                    $version
                );
            }
        }
    }

    /**
     * Passes a client's "notifications/cancelled" on to the transport, which ends the
     * subscription opened by that request, if there is one. Any other request has been
     * answered by the time the next message is read, so there is nothing left to cancel.
     *
     * @param Request|BatchRequest $request The message about to be executed.
     *
     * @return void
     */
    private function cancelSubscription(Request|BatchRequest $request): void
    {
        if (!$this->transport instanceof StreamingTransport
            || !$request instanceof Request
            || !$request->isNotification()
            || $request->method() !== 'notifications/cancelled'
        ) {
            return;
        }

        $requestId = $request->params()['requestId'] ?? null;
        if (is_float($requestId)
            && floor($requestId) === $requestId
            && abs($requestId) <= BaseTransport::MAX_SAFE_INTEGER
        ) {
            // Some clients write integers as 1.0; the transport reads request ids the same way.
            $requestId = (int) $requestId;
        }
        // The specification has malformed cancellations ignored.
        if (is_int($requestId) || is_string($requestId)) {
            $this->transport->cancel($requestId);
        }
    }

    /**
     * Opens the subscription that "subscriptions/listen" set up, and hands it over to the
     * transport. Its id is that of the request, which the procedure does not know.
     *
     * @param Subscription $subscription The subscription to open.
     * @param Response $rpcResponse The response that carries it, which is never sent.
     * @param Request|BatchRequest $rpcRequest The request being handled.
     *
     * @return Response
     */
    private function openSubscription(
        Subscription $subscription,
        Response $rpcResponse,
        Request|BatchRequest $rpcRequest
    ): Response {
        $id = $rpcResponse->id();
        if ($id === null) {
            // Without an id there is nothing to identify the messages by.
            $subscription->cancel();
            $this->transport->validatePostExecution($rpcResponse);

            return $rpcResponse;
        }

        if (!$this->transport instanceof StreamingTransport) {
            // Only for an application's own procedure that returns a subscription:
            // "subscriptions/listen" does not exist for such a transport.
            $subscription->cancel();

            return $this->writeErrorResponse(ErrorException::fromErrorCode(ErrorCodes::METHOD_NOT_FOUND), $rpcRequest);
        }

        $subscription->open($id);
        try {
            $this->transport->stream($subscription);
        } catch (ProcedureException $exception) {
            $subscription->cancel();

            return $this->writeErrorResponse($exception, $rpcRequest);
        }

        return $subscription->closingResponse();
    }

    /**
     * Makes the response of a tool that has reported progress, the same way as the JSON-RPC
     * server and {@see self::handle()} do for any other.
     *
     * Called on a copy without the transport. The transport keeps the response body, which keeps
     * the tool: if the tool kept the transport too, dropping the response would not stop it.
     *
     * @param Request $request The "tools/call" request.
     * @param \Closure(): Result $outcome Returns the result, or throws.
     *
     * @return Response
     */
    private function respondTo(Request $request, \Closure $outcome): Response
    {
        try {
            $response = new Response(result: $outcome(), id: $request->id(), request: $request);
        } catch (ErrorException $exception) {
            $response = new Response(error: $exception->toError(), id: $request->id(), request: $request);
        } catch (\Throwable $exception) {
            $error = new Error(ErrorCodes::INTERNAL_ERROR->value, ErrorCodes::INTERNAL_ERROR->message());
            $error->setOriginalException($exception);
            $response = new Response(error: $error, id: $request->id(), request: $request);
        }

        $response = $this->withAllowedErrorCodes($response);
        if ($this->debug && $response->isError()) {
            $response->error()->useExceptionAsData();
        }

        return $response;
    }

    /**
     * Makes sure no error is sent with a code the MCP specification does not allow (see
     * {@see McpErrorCodes::toAllowedCode()}), whichever procedure or transport raised it.
     *
     * The JSON-RPC server reports parameters that do not fit a procedure as such a code
     * (-32099), or as "Internal error" for an unknown one. Both become "Invalid params".
     *
     * @param Response|BatchResponse $response The response to check.
     *
     * @return Response|BatchResponse The same response, or a copy with other error codes.
     */
    private function withAllowedErrorCodes(Response|BatchResponse $response): Response|BatchResponse
    {
        $error = $response instanceof Response ? $response->error() : null;
        if ($error === null) {
            return $response;
        }

        $cause = $error->originalException();
        $reason = $cause instanceof \Error ? $this->parameterMismatch($cause) : null;
        $code = McpErrorCodes::toAllowedCode($error->code());
        if ($reason !== null) {
            $error = new Error(
                ErrorCodes::INVALID_PARAMS->value,
                ErrorCodes::INVALID_PARAMS->message(),
                ['reason' => $reason],
                $cause
            );
        } elseif ($code !== $error->code()) {
            // A TypeError here is a fault inside a procedure, which the JSON-RPC server
            // reports as "Procedure is not callable".
            $message = $cause instanceof \TypeError ? ErrorCodes::INTERNAL_ERROR->message() : $error->message();
            $error = new Error($code, $message, $error->data(), $cause);
        } else {
            return $response;
        }

        return new Response(error: $error, id: $response->id(), request: $response->request());
    }

    /**
     * Describes how a request's parameters do not fit the procedure they were passed to,
     * if that is what raised the error -- as opposed to a fault inside the procedure.
     *
     * They differ in where the error surfaced: PHP raises an unknown parameter in the
     * JSON-RPC server's own file, and a missing or wrongly typed one on entry to the
     * procedure, which is then the first stack frame, called from that file, with a
     * message naming that very procedure.
     *
     * @param \Error $error The error raised while running a procedure.
     *
     * @return string|null A description for the client, or null for any other error.
     */
    private function parameterMismatch(\Error $error): ?string
    {
        $callerFile = (new \ReflectionClass(RpcServer::class))->getFileName();
        $message = $error->getMessage();
        // The procedure is called through call_user_func_array(), so its own frame has no
        // file, and the next one is that call.
        [$frame, $call] = $error->getTrace() + [[], []];
        if (!isset($frame['file'])
            && ($call['file'] ?? null) === $callerFile
            && $call['function'] === 'call_user_func_array'
        ) {
            // The name of an anonymous class has a NUL byte, where PHP cuts the name off in
            // its messages; in some of them, that includes the method.
            $procedure = explode("\0", (isset($frame['class']) ? $frame['class'] . '::' : '') . $frame['function'])[0];
            if ($error instanceof \ArgumentCountError
                && str_starts_with($message, 'Too few arguments to function ' . $procedure)
            ) {
                return 'A required parameter is missing';
            }
            $pattern = '/^' . preg_quote($procedure, '/')
                . '\(\): Argument #\d+ \(\$(\w+)\) (not passed|must be of type )/';

            return $error instanceof \TypeError && preg_match($pattern, $message, $matches) === 1
                ? sprintf(
                    $matches[2] === 'not passed'
                        ? 'The "%s" parameter is missing'
                        : 'The "%s" parameter has the wrong type',
                    $matches[1]
                )
                : null;
        }

        if ($error->getFile() !== $callerFile) {
            return null;
        }

        return match (true) {
            preg_match('/^Unknown named parameter \$(.+)$/s', $message, $matches) === 1
                => sprintf('Unknown parameter "%s"', $matches[1]),
            str_starts_with($message, 'Named parameter '),
            str_starts_with($message, 'Cannot use positional argument after named argument')
                => 'The parameters must be passed by name',
            default => null,
        };
    }

    /**
     * Builds an error response from a validation/read failure, runs it
     * through the transport's post-execution hook and writes it, the same
     * way a failed procedure call's response would be handled.
     *
     * The response's id is taken from the request when one was
     * successfully read (e.g. a `validatePreExecution()` failure), or from
     * the rejected message (see {@see InvalidRequestException}), so the
     * error body is preserved rather than discarded — {@see
     * \Alcedo\Rml\JsonRpc\DTO\Response::jsonSerialize()} returns nothing at
     * all once the id is null, which is how an empty JSON-RPC body is told
     * apart from a notification. When the failure happened before a request
     * could be read at all (e.g. `validateInput()`), or the request was a
     * batch, there is no single meaningful id to use, so a `0` placeholder
     * is used instead of leaving it null, to keep the error body intact.
     *
     * A rejected notification is never answered: its response has a null id, and is
     * only passed to the post-execution hook, not written.
     *
     * @param ProcedureException|ErrorException $exception The caught failure.
     * @param Request|BatchRequest|null $rpcRequest The request that was being handled, if read.
     *
     * @return Response
     */
    private function writeErrorResponse(
        ProcedureException|ErrorException $exception,
        Request|BatchRequest|null $rpcRequest
    ): Response {
        $isNotification = $rpcRequest instanceof Request && $rpcRequest->isNotification()
            || $exception instanceof InvalidRequestException && $exception->isNotification();
        $id = match (true) {
            $isNotification => null,
            $rpcRequest instanceof Request => $rpcRequest->id(),
            $exception instanceof InvalidRequestException => $exception->requestId() ?? 0,
            default => 0,
        };

        if ($exception instanceof ErrorException) {
            $error = $exception->toError();
        } else {
            $error = new Error($exception->getCode(), $exception->getMessage(), $exception->getData());
        }
        $error->setOriginalException($exception);
        $rpcResponse = $this->withAllowedErrorCodes(new Response(error: $error, id: $id));

        $this->transport->validatePostExecution($rpcResponse);
        // The specification defines the data of this error: a client picks another version from it.
        if ($this->debug && !$exception instanceof UnsupportedProtocolVersionError) {
            $rpcResponse->error()->useExceptionAsData();
        }
        if (!$isNotification) {
            $this->transport->write($rpcResponse);
        }

        return $rpcResponse;
    }
}
