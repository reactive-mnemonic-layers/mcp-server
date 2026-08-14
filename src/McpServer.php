<?php

namespace Alcedo\Rml\McpServer;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\JsonRpc\Server as RpcServer;
use Psr\Container\ContainerInterface;

class McpServer
{
    private RpcServer $rpcServer;

    public function __construct(ContainerInterface $mcpProcedures)
    {
        $this->rpcServer = new RpcServer(new RequestFactory(), $mcpProcedures);
    }

    public function execute(Request|BatchRequest $request): Response|BatchResponse
    {
        return $this->rpcServer->execute($request);
    }
}
