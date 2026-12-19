<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use Nyholm\Psr7\Request as HttpRequest;
use Nyholm\Psr7\Response as HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Sends notifications through the real transports and server: none may be answered,
 * whether it is accepted or not.
 */
class NotificationTest extends TestCase
{
    private const string META = '"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28",'
        . '"io.modelcontextprotocol/clientCapabilities":{}}';

    private const string CANCELLED = '{"jsonrpc":"2.0","method":"notifications/cancelled",'
        . '"params":{"requestId":"123","reason":"User requested cancellation"}}';

    private int $toolCalls = 0;

    /**
     * @return array<string, array{string, int}> The message and the expected HTTP status.
     */
    public static function notifications(): array
    {
        return [
            'cancelled, as in the specification' => [self::CANCELLED, 202],
            'cancelled, with _meta' => ['{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":1,' . self::META . '}}', 202],
            'unknown' => ['{"jsonrpc":"2.0","method":"notifications/unknown"}', 202],
            'malformed params' => ['{"jsonrpc":"2.0","method":"notifications/cancelled","params":"x"}', 400],
            'malformed _meta' => ['{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"_meta":"x"}}', 400],
            'no jsonrpc' => ['{"method":"notifications/cancelled"}', 400],
            'request method without an id or _meta' => ['{"jsonrpc":"2.0","method":"tools/call","params":{"name":"delete"}}', 400],
        ];
    }

    #[DataProvider('notifications')]
    public function testStdioNeverAnswersANotification(string $message, int $status): void
    {
        $input = fopen('php://memory', 'w+');
        fwrite($input, $message . "\n" . '{"jsonrpc":"2.0","id":"next","method":"tools/list","params":{' . self::META . '}}' . "\n");
        rewind($input);
        $output = fopen('php://memory', 'w+');

        $this->server()->withTransport(new StdioTransport($input, $output))->serve(new Server('test', '1.0.0'));

        rewind($output);
        $lines = explode("\n", trim(stream_get_contents($output)));
        self::assertCount(1, $lines);
        self::assertSame('next', json_decode($lines[0], true)['id']);
        self::assertSame(0, $this->toolCalls);
    }

    #[DataProvider('notifications')]
    public function testHttpReportsOnlyAStatusForANotification(string $message, int $status): void
    {
        self::assertSame($status, $this->post($message)->getStatusCode());
        self::assertSame(0, $this->toolCalls);
    }

    public function testHttpAcceptsANotificationWithMatchingHeaders(): void
    {
        $headers = ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'notifications/cancelled'];

        self::assertSame(202, $this->post(self::CANCELLED, $headers)->getStatusCode());
    }

    public function testHttpRejectsANotificationWhoseMethodHeaderDoesNotMatch(): void
    {
        self::assertSame(400, $this->post(self::CANCELLED, ['Mcp-Method' => 'tools/list'])->getStatusCode());
    }

    public function testHttpRejectsANotificationWhoseVersionHeaderDoesNotMatch(): void
    {
        $message = '{"jsonrpc":"2.0","method":"notifications/cancelled","params":{' . self::META . '}}';

        self::assertSame(400, $this->post($message, ['MCP-Protocol-Version' => '1900-01-01'])->getStatusCode());
    }

    public function testDevModeDoesNotAnswerARejectedNotification(): void
    {
        $input = fopen('php://memory', 'w+');
        fwrite($input, '{"jsonrpc":"2.0","method":"notifications/cancelled","params":"x"}' . "\n");
        rewind($input);
        $output = fopen('php://memory', 'w+');

        $this->server()->inDevMode()->withTransport(new StdioTransport($input, $output))->serve(new Server('test', '1.0.0'));

        self::assertSame(0, fstat($output)['size']);
    }

    /**
     * Posts a message, and checks that the response has no body.
     */
    private function post(string $message, array $headers = []): \Psr\Http\Message\ResponseInterface
    {
        $request = new HttpRequest('POST', 'http://localhost/mcp', $headers + [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ], $message);
        $transport = new HttpTransport($request, new HttpResponse());

        $response = $this->server()->withTransport($transport)->handle(new Server('test', '1.0.0'));

        self::assertTrue($response->isNotification());
        self::assertSame('', (string) $transport->getOutput()->getBody());

        return $transport->getOutput();
    }

    private function server(): McpServer
    {
        $tools = $this->createStub(ToolsContainer::class);
        $tools->method('list')->willReturn([]);
        $tools->method('has')->willReturn(true);
        $tools->method('get')->willReturn(function (): string {
            $this->toolCalls++;

            return 'deleted';
        });
        $procedure = new ToolsProcedure($tools);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => $id === ToolsProcedure::class);
        $container->method('get')->willReturn($procedure);

        return new McpServer(new McpProtocol(null, $procedure, null, null, $container), new RequestFactory());
    }
}
