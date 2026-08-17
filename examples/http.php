<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\DTO\Error;
use Alcedo\Rml\JsonRpc\Server;
use Alcedo\Rml\McpServer\Exception\ProcedureException;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Log\NullLogger;

require_once 'server.php';
/** @var Server $server */

$psrFactory = new Psr17Factory();
$input = $psrFactory->createStreamFromResource(fopen('php://input', 'r'));
$request = $psrFactory->createServerRequest($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'])
    ->withBody($input);
$response  = $psrFactory->createResponse()->withHeader('Content-Type', 'application/json');
$transport = new HttpTransport();

try {
    $rpcRequest = $transport->readInput($request);
    $rpcResponse = $server->execute($rpcRequest);
    if ($rpcResponse->isError()) {
        $error = $rpcResponse->error();
        $code = $error->code();
        $originalException = $error->originalException();
        if ($code >= ErrorCodes::SERVER_ERROR_START && $code <= ErrorCodes::SERVER_ERROR_END && $originalException instanceof ProcedureException) {
            $response = $response->withStatus($originalException->getHttpCode());
        }
    }
    if (!$rpcResponse->isNotification()) {
        $transport->writeOutput($rpcResponse, $response);
    }
} catch (\Throwable $exception) {
    if (!$rpcRequest->isNotification()) {
        $transport->writeOutput(
            new Response(
                error: new Error($exception->getCode(), $exception->getMessage()),
                id: $rpcRequest->id()
            ),
            $response
        );
    }
}

/**
 * Emit the response to the output
 *
 * The following lines are slightly modified version of Slim\ResponseEmitter
 *
 * @see Slim Documentation {@see https://github.com/slimphp/Slim}
 */
$statusLine = sprintf(
    'HTTP/%s %s %s',
    $response->getProtocolVersion(),
    $response->getStatusCode(),
    $response->getReasonPhrase()
);
header($statusLine, true, $response->getStatusCode());
foreach ($response->getHeaders() as $name => $values) {
    $first = true;
    foreach ($values as $value) {
        $header = sprintf('%s: %s', $name, $value);
        header($header, $first);
        $first = false;
    }
}

if (!$rpcRequest->isNotification()) {
    $lineLength = 256;
    $body = $response->getBody();
    $body->seek(0);
    while (!$body->eof()) {
        echo $body->read($lineLength);
    }
    echo PHP_EOL;
}
