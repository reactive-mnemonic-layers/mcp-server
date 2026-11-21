<?php

namespace Alcedo\Rml\McpServer\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Contract\Transport;
use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Base implementation shared by all transports, providing optional PSR-3
 * logging support to concrete transport implementations.
 */
abstract class BaseTransport implements Transport
{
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
     * is only a SHOULD and is not required here.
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
            if (!$params || !array_key_exists('_meta', $params)) {
                $message = 'Request must has "_meta" parameter';
            } else if (!array_key_exists('io.modelcontextprotocol/protocolVersion', $params['_meta'])) {
                $message = 'No protocol version specified in the request';
            } else if (!array_key_exists('io.modelcontextprotocol/clientCapabilities', $params['_meta'])) {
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
