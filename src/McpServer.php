<?php

namespace Alcedo\Rml\McpServer;

use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\JsonRpc\Server as RpcServer;
use Alcedo\Rml\McpServer\Contract\Transport;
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
        $this->transport->validateInput();
        $rpcRequest = $this->transport->read();
        $this->transport->validatePreExecution($rpcRequest);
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
}
