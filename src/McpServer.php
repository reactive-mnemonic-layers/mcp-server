<?php

namespace Alcedo\Rml\McpServer;

use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\JsonRpc\Server as RpcServer;
use Alcedo\Rml\McpServer\Contract\Transport;
use Alcedo\Rml\McpServer\Model\Server;

class McpServer
{
    private ?Transport $transport = null;

    private RpcServer $rpcServer;

    public function __construct(private readonly McpProceduresCollection $mpcProcedures, RequestFactory $factory)
    {
        $this->rpcServer = new RpcServer($factory, $this->mpcProcedures);
    }

    public function withTransport(Transport $transport): self
    {
        $this->transport = $transport;

        return $this;
    }

    public function handle(Server $server): BatchResponse|Response
    {
        if (!$this->transport) {
            throw new \RuntimeException('No server transport set');
        }

        $this->mpcProcedures->init($server);
        $this->transport->validateInput();
        $rpcRequest = $this->transport->read();
        $this->transport->validatePreExecution($rpcRequest);
        $rpcResponse = $this->rpcServer->execute($rpcRequest);
        $this->transport->validatePostExecution($rpcResponse);
        if (!$rpcResponse->isNotification()) {
            $this->transport->write($rpcResponse);
        }

        return $rpcResponse;
    }
}
