<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use Nyholm\Psr7\Request as HttpRequest;
use Nyholm\Psr7\Response as HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Sends malformed messages through the real transports and server: each must be
 * answered with an error, and none may end the stdio loop or escape handle().
 */
class MalformedMessageTest extends TestCase
{
    private const string META = '"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28",'
        . '"io.modelcontextprotocol/clientCapabilities":{}}';

    /**
     * @return array<string, array{string, int, int|string}> The message, and the expected
     *                                                       error code and response id.
     */
    public static function malformedMessages(): array
    {
        $deep = str_repeat('[', 509) . str_repeat(']', 509);

        return [
            'number' => ['42', -32600, 0],
            'string' => ['"x"', -32600, 0],
            'null' => ['null', -32600, 0],
            'empty object' => ['{}', -32600, 0],
            'batch of scalars' => ['[1,2]', -32600, 0],
            'object with a "0" key' => ['{"0":1,"id":1}', -32600, 0],
            'no jsonrpc' => ['{"id":7,"method":"server/discover"}', -32600, 7],
            'params is a string' => ['{"jsonrpc":"2.0","id":1,"method":"server/discover","params":"x"}', -32600, 1],
            'id is an object' => ['{"jsonrpc":"2.0","id":{},"method":"server/discover"}', -32600, 0],
            'id is null' => ['{"jsonrpc":"2.0","id":null,"method":"server/discover"}', -32600, 0],
            'id is a fraction' => ['{"jsonrpc":"2.0","id":1.5,"method":"server/discover"}', -32600, 0],
            'id is too large a number' => ['{"jsonrpc":"2.0","id":1e300,"method":"server/discover"}', -32600, 0],
            'no method' => ['{"jsonrpc":"2.0","id":"a"}', -32600, 'a'],
            'method is an array' => ['{"jsonrpc":"2.0","id":"a","method":["x"]}', -32600, 'a'],
            'reserved method name' => ['{"jsonrpc":"2.0","id":"a","method":"rpc.x"}', -32600, 'a'],
            '_meta is a string' => ['{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"_meta":"x"}}', -32602, 1],
            '_meta is null' => ['{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"_meta":null}}', -32602, 1],
            // Decodes to INF, which the error repeating the params cannot encode again.
            'number out of range' => ['{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"a":1e999}}', -32603, 1],
            // Readable, but too deep to encode again once nested in an error.
            'deeply nested params' => ['{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"a":' . $deep . '}}', -32602, 1],
        ];
    }

    #[DataProvider('malformedMessages')]
    public function testStdioAnswersWithAnErrorAndHandlesTheNextMessage(string $message, int $code, int|string $id): void
    {
        $input = fopen('php://memory', 'w+');
        fwrite($input, $message . "\n");
        fwrite($input, '{"jsonrpc":"2.0","id":"next","method":"server/discover","params":{' . self::META . '}}' . "\n");
        rewind($input);
        $output = fopen('php://memory', 'w+');

        $this->server()->withTransport(new StdioTransport($input, $output))->serve(new Server('test', '1.0.0'));

        rewind($output);
        $lines = explode("\n", trim(stream_get_contents($output)));
        self::assertCount(2, $lines);
        $this->assertError($lines[0], $code, $id);
        $next = json_decode($lines[1], true);
        self::assertSame('next', $next['id']);
        self::assertArrayHasKey('result', $next);
    }

    #[DataProvider('malformedMessages')]
    public function testHttpAnswersWithAnError(string $message, int $code, int|string $id): void
    {
        $request = new HttpRequest('POST', 'http://localhost/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'server/discover',
        ], $message);
        $transport = new HttpTransport($request, new HttpResponse());

        $this->server()->withTransport($transport)->handle(new Server('test', '1.0.0'));

        $this->assertError((string) $transport->getOutput()->getBody(), $code, $id);
        self::assertSame(400, $transport->getOutput()->getStatusCode());
    }

    /**
     * @return array<string, array{string, int, int, int}> The message, and the expected error
     *                                                     code, response id and HTTP status.
     */
    public static function messagesRejectedWithAStatus(): array
    {
        $request = static fn (string $params): string
            => '{"jsonrpc":"2.0","id":1,"method":"server/discover"' . $params . '}';
        $version = '"io.modelcontextprotocol/protocolVersion":"2026-07-28"';
        $capabilities = '"io.modelcontextprotocol/clientCapabilities":{}';

        return [
            'empty body' => ['', -32700, 0, 400],
            'truncated JSON' => ['{"jsonrpc":', -32700, 0, 400],
            'no params' => [$request(''), -32602, 1, 400],
            'no _meta' => [$request(',"params":{"a":1}'), -32602, 1, 400],
            'empty _meta' => [$request(',"params":{"_meta":{}}'), -32602, 1, 400],
            'no protocol version' => [$request(',"params":{"_meta":{' . $capabilities . '}}'), -32602, 1, 400],
            'no client capabilities' => [$request(',"params":{"_meta":{' . $version . '}}'), -32602, 1, 400],
            // The same code, but for the method's own parameters: the request is well-formed.
            'unknown parameter' => [$request(',"params":{"a":1,' . self::META . '}'), -32602, 1, 200],
        ];
    }

    #[DataProvider('messagesRejectedWithAStatus')]
    public function testHttpStatusTellsAMalformedRequestFromAFailedOne(string $message, int $code, int $id, int $status): void
    {
        $transport = new HttpTransport(new HttpRequest('POST', 'http://localhost/mcp', [
            'Content-Type' => 'application/json',
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'server/discover',
        ], $message), new HttpResponse());

        $this->server()->withTransport($transport)->handle(new Server('test', '1.0.0'));

        self::assertSame($status, $transport->getOutput()->getStatusCode());
        $this->assertError((string) $transport->getOutput()->getBody(), $code, $id);
    }

    #[TestWith(['1.0', 1])]
    #[TestWith(['1e3', 1000])]
    #[TestWith(['-2.0', -2])]
    public function testAnIntegerIdWrittenAsAFloatIsAccepted(string $id, int $expected): void
    {
        $input = fopen('php://memory', 'w+');
        fwrite($input, '{"jsonrpc":"2.0","id":' . $id . ',"method":"server/discover","params":{' . self::META . '}}' . "\n");
        rewind($input);
        $output = fopen('php://memory', 'w+');

        $this->server()->withTransport(new StdioTransport($input, $output))->serve(new Server('test', '1.0.0'));

        rewind($output);
        $response = json_decode(stream_get_contents($output), true);
        self::assertSame($expected, $response['id']);
        self::assertArrayHasKey('result', $response);
    }

    private function assertError(string $json, int $code, int|string $id): void
    {
        $response = json_decode($json, true, 1024);
        self::assertIsArray($response);
        self::assertSame($id, $response['id']);
        self::assertSame($code, $response['error']['code']);
    }

    private function server(): McpServer
    {
        $procedure = new ServerProcedure();
        $container = new class ($procedure) implements ContainerInterface {
            public function __construct(private readonly ServerProcedure $procedure)
            {
            }

            public function get(string $id): ServerProcedure
            {
                return $this->procedure;
            }

            public function has(string $id): bool
            {
                return $id === ServerProcedure::class;
            }
        };

        return new McpServer(new McpProtocol($procedure, null, null, null, $container), new RequestFactory());
    }
}
