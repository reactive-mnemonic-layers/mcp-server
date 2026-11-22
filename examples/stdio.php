<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\McpServer\Exception\EndOfInputException;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Transport\StdioTransport;

require_once 'server.php';
/** @var McpServer $rpcServer */

$repository = new ServerRepository();
$server = $repository->getDefault();
$rpcServer->withTransport(new StdioTransport(STDIN, STDOUT));

// A stdio server stays alive for the lifetime of the client connection,
// dispatching one newline-delimited JSON-RPC message per handle() call.
// StdioTransport::read() throws EndOfInputException once the client closes
// stdin, which is the clean, expected signal to stop (see the MCP
// specification's stdio transport shutdown rules) - not an error to log.
while (true) {
    try {
        $rpcServer->handle($server);
    } catch (EndOfInputException) {
        break;
    }
}
