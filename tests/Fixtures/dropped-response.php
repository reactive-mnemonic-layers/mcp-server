<?php

/**
 * Drops the HTTP response of a tool that has reported progress, as an emitter that gives up does,
 * and prints what happened. A process of its own, because Xdebug keeps objects alive.
 */

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/ProgressTool.php';

use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Progress\Progress;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Tests\Fixtures\ProgressTool;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use Psr\Container\ContainerInterface;

$tools = new class () implements ToolsContainer {
    public function list(string $cursor): array
    {
        return [];
    }

    public function has(string $id): bool
    {
        return true;
    }

    public function get(string $id): ProgressTool
    {
        return new ProgressTool(static function (Progress $progress): string {
            try {
                $progress->report(1);
            } finally {
                $progress->report(2);
                echo 'cleaned up, ';
            }

            return 'done';
        });
    }
};
$procedure = new ToolsProcedure($tools);
$container = new class ($procedure) implements ContainerInterface {
    public function __construct(private readonly ToolsProcedure $procedure)
    {
    }

    public function get(string $id): ToolsProcedure
    {
        return $this->procedure;
    }

    public function has(string $id): bool
    {
        return true;
    }
};

// The procedures and the protocol stay, as in a process that handles many requests.
$protocol = new McpProtocol(null, $procedure, null, null, $container);
$transport = new HttpTransport(new Request('POST', 'http://localhost/mcp', [
    'Content-Type' => 'application/json',
    'Accept' => 'application/json, text/event-stream',
    'MCP-Protocol-Version' => '2026-07-28',
    'Mcp-Method' => 'tools/call',
    'Mcp-Name' => 'tool',
], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'tool', '_meta' => [
    'progressToken' => 'abc',
    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
    'io.modelcontextprotocol/clientCapabilities' => [],
]]])), new Response());
new McpServer($protocol, new RequestFactory())->withTransport($transport)->handle(new Server('test', '1.0.0'));
$response = $transport->getOutput();
$response->getBody()->read(8192);

echo 'paused, ';
unset($transport, $response);
echo 'end';
