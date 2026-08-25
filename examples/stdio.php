<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\DTO\Error;
use Alcedo\Rml\JsonRpc\Server;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use Psr\Log\NullLogger;

require_once 'server.php';
/** @var Server $rpcServer */

$transport = new StdioTransport(STDIN, STDOUT);
$repository = new ServerRepository();

$server = $repository->getDefault();
$rpcResponse = $server->serve($rpcServer, $transport);
