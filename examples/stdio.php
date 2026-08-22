<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\DTO\Error;
use Alcedo\Rml\JsonRpc\Server;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use Psr\Log\NullLogger;

require_once 'server.php';

/** @var Server $server */

$transport = new StdioTransport(STDIN, STDOUT);

try {
    $transport->validateInput();
    $request = $transport->read();
    $transport->validatePreExecution($request);
    $response = $server->execute($request);
    if (!$response->isNotification()) {
        $transport->write($response);
    }
} catch (\Throwable $exception) {
    $transport->write(
        new Response(error: new Error($exception->getCode(), $exception->getMessage()))
    );
}

// Init transport with input and output in constructor.
// $server = $repository->findByName($name = 'default');
// $server->serve($rpcServer, $transport)
// Model\Server::server($rpcServer, $transport) { $transport->readInput() |> $rpcServer->execute() |> $transport->writeOutput(); }