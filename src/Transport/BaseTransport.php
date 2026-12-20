<?php

namespace Alcedo\Rml\McpServer\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Contract\Transport;
use Alcedo\Rml\McpServer\Exception\BatchRequestNotSupportedException;
use Alcedo\Rml\McpServer\Exception\InvalidRequestException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\Error;
use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Base implementation shared by all transports, providing optional PSR-3
 * logging support to concrete transport implementations.
 */
abstract class BaseTransport implements Transport
{
    /**
     * The nesting depth allowed in a response. Twice the depth json_decode() accepts in
     * a request, since an error response can carry the request's params nested inside it.
     */
    private const int MAX_OUTPUT_DEPTH = 1024;

    /**
     * The largest integer a float represents exactly, without also standing for others.
     *
     * @internal
     */
    public const int MAX_SAFE_INTEGER = 2 ** 53 - 1;

    /**
     * @var RequestFactory|null Lazily built, then reused for every message this
     *                          transport reads.
     */
    private ?RequestFactory $requestFactory = null;

    /**
     * Creates a new transport.
     *
     * @param mixed $input The transport-specific source requests are read from.
     * @param mixed $output The transport-specific sink responses are written to.
     * @param LoggerInterface|null $logger Optional logger used to record transport activity.
     */
    public function __construct(
        protected mixed $input,
        protected mixed $output,
        protected ?LoggerInterface $logger = null
    ) {
        // ...
    }

    /**
     * Ensures every request in the (batch) request carries a `_meta` bag
     * with a protocol version and the client's capabilities. Per the MCP
     * specification, `io.modelcontextprotocol/clientCapabilities` is
     * required on every request, while `io.modelcontextprotocol/clientInfo`
     * is only a SHOULD and is not required here. None of it is required on a
     * notification (see {@see self::isMcpNotification()}).
     *
     * @param Request|BatchRequest $request The request to validate.
     *
     * @return void
     *
     * @throws ErrorException If a request is missing the required `_meta` entries.
     */
    public function validatePreExecution(Request|BatchRequest $request): void
    {
        if ($request instanceof BatchRequest) {
            foreach ($request->getArrayCopy() as $rpcRequest) {
                $this->validatePreExecution($rpcRequest);
            }
        } else {
            $params = $request->params();
            $message = '';
            $isMcpNotification = $this->isMcpNotification($request);
            if ($isMcpNotification && !array_key_exists('_meta', $params)) {
                return;
            }

            if (!$params || !array_key_exists('_meta', $params)) {
                $message = 'Request must has "_meta" parameter';
            } else if (!is_array($params['_meta'])) {
                $message = 'The "_meta" parameter must be an object';
            } else if (!array_key_exists('io.modelcontextprotocol/protocolVersion', $params['_meta'])) {
                $message = $isMcpNotification ? '' : 'No protocol version specified in the request';
            } else if (!is_string($params['_meta']['io.modelcontextprotocol/protocolVersion'])) {
                $message = 'The protocol version must be a string';
            } else if (!$isMcpNotification
                && !array_key_exists('io.modelcontextprotocol/clientCapabilities', $params['_meta'])
            ) {
                $message = 'No client capabilities specified in the request';
            }

            if ($message) {
                $this->log($message, LogLevel::ERROR);

                throw ErrorException::fromErrorCode(ErrorCodes::INVALID_PARAMS, null, [
                    'reason' => $message,
                    'params' => $params,
                ]);
            }
        }
    }

    /**
     * Hook for inspecting or adjusting the response after execution. The
     * base implementation does nothing; transports override it as needed.
     *
     * @param Response|BatchResponse $response The response to inspect.
     *
     * @return void
     */
    public function validatePostExecution(Response|BatchResponse $response): void
    {
        // TODO: Implement validatePostExecution() method.
    }

    /**
     * Builds the request from a decoded JSON message, checking its shape first: the
     * JSON-RPC library's factory raises a TypeError for members of the wrong type, which
     * would end a long-running server.
     *
     * @param mixed $message The decoded JSON message.
     * @param string $perMessageUnit How this transport carries each message (e.g. "line"),
     *                               named in the error for a batch.
     *
     * @return Request
     *
     * @throws BatchRequestNotSupportedException If the message is a JSON-RPC batch.
     * @throws InvalidRequestException If the message is not a valid JSON-RPC request.
     */
    protected function createRequest(mixed $message, string $perMessageUnit): Request
    {
        // The factory takes anything with a "0" key for a batch.
        if (is_array($message) && array_key_exists(0, $message)) {
            $this->log('Batch request rejected: every message must be its own ' . $perMessageUnit, LogLevel::ERROR);

            throw BatchRequestNotSupportedException::create($perMessageUnit);
        }

        $id = is_array($message) ? ($message['id'] ?? null) : null;
        if (is_float($id) && floor($id) === $id && abs($id) <= self::MAX_SAFE_INTEGER) {
            // Some clients write integers as 1.0 or 1e3, which json_decode() makes floats.
            $id = $message['id'] = (int) $id;
        }
        $hasUsableId = is_int($id) || is_string($id);
        $reason = match (true) {
            !is_array($message) => 'The message must be a JSON object',
            ($message['jsonrpc'] ?? null) !== Request::VERSION => 'The "jsonrpc" member must be "2.0"',
            array_key_exists('id', $message) && !$hasUsableId => 'The "id" member must be a string or an integer',
            !is_string($message['method'] ?? null) || $message['method'] === '' => 'The "method" member must be a non-empty string',
            !is_array($message['params'] ?? []) => 'The "params" member must be an object',
            default => null,
        };

        if ($reason === null) {
            $request = ($this->requestFactory ??= new RequestFactory())->fromArray($message);
            if ($request instanceof Request) {
                return $request;
            }
            // E.g. a method name in the namespace JSON-RPC reserves.
            $reason = $request instanceof Response && $request->isError()
                ? $request->error()->message()
                : 'The message is not a request';
        }

        $this->log('Invalid request: ' . $reason, LogLevel::ERROR);

        // Without a method name there is no telling a notification from a broken request.
        $isNotification = is_array($message) && !array_key_exists('id', $message)
            && is_string($message['method'] ?? null) && $message['method'] !== '';

        throw InvalidRequestException::create($reason, $hasUsableId ? $id : null, $isNotification);
    }

    /**
     * Tells whether a message is an MCP notification, e.g. "notifications/cancelled". The
     * specification requires request metadata only on requests. A message that merely
     * omits its id is not enough: "tools/call" without an id would otherwise run without
     * any of the checks a request gets.
     *
     * @param Request $request The message to check.
     *
     * @return bool
     */
    protected function isMcpNotification(Request $request): bool
    {
        return $request->isNotification() && str_starts_with($request->method(), 'notifications/');
    }

    /**
     * Encodes a response as JSON. A response that cannot be encoded is replaced by an
     * "Internal error" for the same request, so that one such response does not end a
     * long-running server. A client can cause it: the JSON number 1e999 decodes to INF,
     * which cannot be encoded again when an error response repeats the request's params.
     *
     * @param Response|BatchResponse $response The response to encode.
     * @param int $flags The json_encode() flags.
     *
     * @return string
     *
     * @throws OutputWriteFailedException If neither the response nor its replacement can
     *                                    be encoded, or the response has no id to answer to.
     */
    protected function encodeResponse(Response|BatchResponse $response, int $flags = 0): string
    {
        $encoded = json_encode($response, $flags, self::MAX_OUTPUT_DEPTH);
        if ($encoded !== false) {
            return $encoded;
        }

        $message = 'Cannot serialize output to JSON: ' . json_last_error_msg();
        $this->log($message, LogLevel::ERROR);

        $id = $response instanceof Response ? $response->id() : null;
        $encoded = $id === null ? false : json_encode(new Response(
            error: new Error(ErrorCodes::INTERNAL_ERROR->value, ErrorCodes::INTERNAL_ERROR->message()),
            id: $id
        ), $flags);
        if ($encoded === false) {
            throw new OutputWriteFailedException($message);
        }

        return $encoded;
    }

    /**
     * Encodes a notification as JSON. One that cannot be encoded is logged and left out,
     * since the other messages of its subscription can still be sent.
     *
     * @param Notification $notification The notification to encode.
     * @param int $flags The json_encode() flags.
     *
     * @return string|null The JSON, or null to leave the notification out.
     */
    protected function encodeNotification(Notification $notification, int $flags = 0): ?string
    {
        $encoded = json_encode($notification, $flags);
        if ($encoded === false) {
            $this->log(
                'Notification left out, cannot serialize it to JSON: ' . json_last_error_msg(),
                LogLevel::ERROR,
                ['method' => $notification->method()]
            );

            return null;
        }

        return $encoded;
    }

    /**
     * Logs a message through the configured logger, if any.
     *
     * @param string $message The message to log.
     * @param LogLevel|string $level The severity level of the message.
     * @param array $context The context of the message
     *
     * @return void
     */
    protected function log(string $message, LogLevel|string $level = LogLevel::DEBUG, array $context = []): void
    {
        $this->logger?->log($level, $message, $context);
    }
}
