<?php

namespace Alcedo\Rml\McpServer;

use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Error;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\JsonRpc\Server as RpcServer;
use Alcedo\Rml\McpServer\Contract\Transport;
use Alcedo\Rml\McpServer\Exception\ProcedureException;
use Alcedo\Rml\McpServer\Model\Server;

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
     * unsupported HTTP method, a missing Content-Type, a request missing
     * its `_meta` bag) is converted into a proper error response — written
     * to the transport like any other response, and still run through
     * {@see Transport::validatePostExecution()} so a transport that reports
     * an HTTP status for the underlying exception (see {@see
     * \Alcedo\Rml\McpServer\Transport\HttpTransport}) gets the chance to do
     * so — instead of propagating out of this method uncaught.
     *
     * @param Server $server The server to handle the request for.
     *
     * @return Response|BatchResponse The response produced by the JSON-RPC server.
     *
     * @throws \RuntimeException If no transport has been set.
     */
    public function handle(Server $server): BatchResponse|Response
    {
        if (!$this->transport) {
            throw new \RuntimeException('No server transport set');
        }

        $this->mcpProtocol->init($server);
        try {
            $this->transport->validateInput();
            $rpcRequest = $this->transport->read();
            $this->transport->validatePreExecution($rpcRequest);
        } catch (ProcedureException|ErrorException $exception) {
            return $this->writeErrorResponse($exception);
        }

        $rpcResponse = $this->rpcServer->execute($rpcRequest);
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
     * Builds an error response from a validation/read failure, runs it
     * through the transport's post-execution hook and writes it, the same
     * way a failed procedure call's response would be handled.
     *
     * @param ProcedureException|ErrorException $exception The caught failure.
     *
     * @return Response
     */
    private function writeErrorResponse(ProcedureException|ErrorException $exception): Response
    {
        if ($exception instanceof ErrorException) {
            $rpcResponse = new Response(error: $exception->toError());
        } else {
            $error = new Error($exception->getCode(), $exception->getMessage(), $exception->getData());
            $error->setOriginalException($exception);
            $rpcResponse = new Response(error: $error);
        }

        $this->transport->validatePostExecution($rpcResponse);
        if ($this->debug) {
            $rpcResponse->error()->useExceptionAsData();
        }
        $this->transport->write($rpcResponse);

        return $rpcResponse;
    }
}
