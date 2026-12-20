<?php

// stdout carries the JSON-RPC protocol: send PHP's own warnings and errors to
// stderr, so that they can neither corrupt the stream nor reach the client.
ini_set('display_errors', 'stderr');

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use Psr\Log\LoggerInterface;

require_once 'server.php';
/** @var McpServer $rpcServer */
/** @var LoggerInterface $logger */

$repository = new ServerRepository();

// A stdio server stays alive for the lifetime of the client connection,
// dispatching one newline-delimited JSON-RPC message per call. serve() loops
// calling handle() until the transport signals end-of-file - the client
// closing stdin - which is the clean, expected way for a stdio server to
// stop (see the MCP specification's stdio transport shutdown rules).
$rpcServer->withTransport(new StdioTransport(STDIN, STDOUT, $logger))
    ->serve($repository->getDefault());
