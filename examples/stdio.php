<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Transport\StdioTransport;

require_once 'server.php';
/** @var McpServer $rpcServer */

$repository = new ServerRepository();
$rpcServer->withTransport(new StdioTransport(STDIN, STDOUT))
    ->handle($repository->getDefault());
