<?php

// The output is the JSON-RPC response: PHP's own warnings and errors would make it invalid, and
// could reach the client. They go to the error log of PHP instead.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Log\LoggerInterface;

require_once 'server.php';
/** @var McpServer $rpcServer */
/** @var LoggerInterface $logger */

$psrFactory = new Psr17Factory();
$input = $psrFactory->createStreamFromResource(fopen('php://input', 'r'));
$request = $psrFactory->createServerRequest($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'])
    ->withBody($input);
// The transport validates the HTTP headers (Origin, Content-Type, Accept,
// MCP-Protocol-Version, Mcp-Method, Mcp-Name), so they must be copied onto the
// PSR-7 request: createServerRequest() does not read them from the globals.
foreach (getallheaders() as $name => $value) {
    $request = $request->withHeader($name, $value);
}
$response  = $psrFactory->createResponse()->withHeader('Content-Type', 'application/json');

$repository = new ServerRepository();
$transport = new HttpTransport($request, $response, $logger);
$rpcResponse = $rpcServer->withTransport($transport)
    ->handle($repository->getDefault());

/**
 * Emit the response to the output
 *
 * The following lines are slightly modified version of Slim\ResponseEmitter
 *
 * @see Slim Documentation {@see https://github.com/slimphp/Slim}
 */
// PSR-7 responses are immutable: the transport may have replaced $response
// internally (e.g. to set an HTTP status for a transport-level failure), so
// the response actually emitted must come from the transport, not the
// original $response variable built above.
$response = $transport->getOutput();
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
    if ($body->isSeekable()) {
        $body->rewind();
    }
    // For "subscriptions/listen", and for tools that report progress, the body is an event stream:
    // send every piece at once, without collecting it in an output buffer first.
    set_time_limit(0);
    // Ending its buffer would otherwise leave a "Content-Encoding" header on plain text.
    ini_set('zlib.output_compression', '0');
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    while (!$body->eof()) {
        echo $body->read(8192);
        flush();
    }
}
