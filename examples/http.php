<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\DTO\Error;
use Alcedo\Rml\JsonRpc\Server;
use Alcedo\Rml\McpServer\Exception\ProcedureException;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;

require_once 'server.php';
/** @var Server $rpcServer */

$psrFactory = new Psr17Factory();

$input = $psrFactory->createStreamFromResource(fopen('php://input', 'r'));

$request = $psrFactory->createServerRequest($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'])
    ->withBody($input);
$response  = $psrFactory->createResponse()->withHeader('Content-Type', 'application/json');

$transport = new HttpTransport($request, $response);
$repository = new ServerRepository();

$server = $repository->getDefault();
$rpcResponse = $server->serve($rpcServer, $transport);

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
$body = $response->getBody();
if (!$rpcResponse || !$rpcResponse->isNotification()) {
    $lineLength = 256;
    $body->seek(0);
    while (!$body->eof()) {
        echo $body->read($lineLength);
    }
    echo PHP_EOL;
}
