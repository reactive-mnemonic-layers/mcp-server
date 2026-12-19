<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Notification\InMemoryNotificationEmitter;
use Alcedo\Rml\McpServer\Procedures\CompletionProcedure;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\CompletionProvider;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use Nyholm\Psr7\Request as HttpRequest;
use Nyholm\Psr7\Response as HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Sends requests with different protocol versions through the real transports and
 * server: an unsupported one must be rejected for every method, before any application
 * code runs.
 */
class ProtocolVersionTest extends TestCase
{
    /**
     * @return array<string, array{string, array}> The method and its parameters.
     */
    public static function methods(): array
    {
        return [
            'server/discover' => ['server/discover', []],
            'tools/list' => ['tools/list', []],
            'tools/call' => ['tools/call', ['name' => 'x']],
            'prompts/list' => ['prompts/list', []],
            'prompts/get' => ['prompts/get', ['name' => 'x']],
            'resources/list' => ['resources/list', []],
            'resources/read' => ['resources/read', ['uri' => 'file:///x']],
            'resources/templates/list' => ['resources/templates/list', []],
            'completion/complete' => ['completion/complete', [
                'ref' => ['type' => 'ref/prompt', 'name' => 'x'],
                'argument' => ['name' => 'a', 'value' => ''],
            ]],
            'subscriptions/listen' => ['subscriptions/listen', []],
            'unknown method' => ['foo/bar', []],
        ];
    }

    #[DataProvider('methods')]
    public function testAnUnsupportedVersionIsRejectedOverStdio(string $method, array $params): void
    {
        $response = json_decode($this->stdio($this->message($method, $params, '1900-01-01')), true);

        self::assertSame(1, $response['id']);
        $this->assertUnsupportedVersion($response['error']);
    }

    #[DataProvider('methods')]
    public function testAnUnsupportedVersionIsRejectedOverHttpWithStatus400(string $method, array $params): void
    {
        $headers = ['MCP-Protocol-Version' => '1900-01-01', 'Mcp-Method' => $method];
        if (isset($params['name']) || isset($params['uri'])) {
            $headers['Mcp-Name'] = $params['name'] ?? $params['uri'];
        }
        $response = $this->http($this->message($method, $params, '1900-01-01'), $headers);

        self::assertSame(400, $response->getStatusCode());
        $this->assertUnsupportedVersion(json_decode((string) $response->getBody(), true)['error']);
    }

    public function testDevModeKeepsTheSupportedVersionsInTheError(): void
    {
        $message = $this->message('server/discover', [], '1900-01-01');
        $response = json_decode($this->stdio($message, $this->server()->inDevMode()), true);

        $this->assertUnsupportedVersion($response['error']);
    }

    public function testALongRunningServerAcceptsANewServerObjectForEveryRequest(): void
    {
        $mcpServer = $this->server();
        $message = $this->message('server/discover', [], '2026-07-28');

        // stdio() passes a new, equal Server object each time.
        $first = json_decode($this->stdio($message, $mcpServer), true);
        $second = json_decode($this->stdio($message, $mcpServer), true);

        self::assertArrayHasKey('result', $first);
        self::assertSame($first, $second);
    }

    public function testAVersionTheServerAddsIsAccepted(): void
    {
        $response = json_decode($this->stdio($this->message('server/discover', [], '2027-01-01')), true);

        self::assertSame(['2027-01-01', '2026-07-28'], $response['result']['supportedVersions']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function versionsThatAreNotStrings(): array
    {
        return ['list' => [['2026-07-28']], 'number' => [20260728], 'null' => [null]];
    }

    #[DataProvider('versionsThatAreNotStrings')]
    public function testAVersionThatIsNotAStringIsInvalidParams(mixed $version): void
    {
        $response = json_decode($this->stdio($this->message('tools/list', [], $version)), true);

        self::assertSame(-32602, $response['error']['code']);
        self::assertSame('The protocol version must be a string', $response['error']['data']['reason']);
    }

    public function testANotificationWithAnUnsupportedVersionIsRejectedWithoutAnAnswer(): void
    {
        $message = $this->message('notifications/cancelled', ['requestId' => 1], '1900-01-01', null);

        self::assertSame('', $this->stdio($message));
        $response = $this->http($message, []);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    public function testANotificationWhoseVersionIsNotAStringIsRejectedWithoutAnAnswer(): void
    {
        $response = $this->http(
            $this->message('notifications/cancelled', ['requestId' => 1], ['x'], null),
            ['MCP-Protocol-Version' => '2026-07-28']
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    public function testANotificationWithOtherMetaButNoVersionIsAccepted(): void
    {
        $message = '{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":1,"_meta":{"a/b":1}}}';

        self::assertSame(202, $this->http($message, [])->getStatusCode());
    }

    private function assertUnsupportedVersion(array $error): void
    {
        self::assertSame([
            'code' => -32022,
            'message' => 'Unsupported protocol version',
            'data' => ['supported' => ['2027-01-01', '2026-07-28'], 'requested' => '1900-01-01'],
        ], $error);
    }

    private function message(string $method, array $params, mixed $version, ?int $id = 1): string
    {
        return json_encode(array_filter(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params + [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => $version,
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            ],
        ]], static fn (mixed $value): bool => $value !== null));
    }

    private function stdio(string $message, ?McpServer $mcpServer = null): string
    {
        $input = fopen('php://memory', 'w+');
        fwrite($input, $message . "\n");
        rewind($input);
        $output = fopen('php://memory', 'w+');
        ($mcpServer ?? $this->server())->withTransport(new StdioTransport($input, $output))->serve($this->model());
        rewind($output);

        return stream_get_contents($output);
    }

    private function http(string $message, array $headers): \Psr\Http\Message\ResponseInterface
    {
        $transport = new HttpTransport(new HttpRequest('POST', 'http://localhost/mcp', $headers + [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ], $message), new HttpResponse());
        $this->server()->withTransport($transport)->handle($this->model());

        return $transport->getOutput();
    }

    private function model(): Server
    {
        return new Server('test', '1.0.0', supportedVersions: ['2027-01-01']);
    }

    /**
     * A server offering every primitive, whose application code must never be called.
     */
    private function server(): McpServer
    {
        $never = function (string $class): object {
            $mock = $this->createMock($class);
            $mock->expects(self::never())->method(self::anything());

            return $mock;
        };
        $services = [];
        foreach ([
            new ServerProcedure(),
            new ToolsProcedure($never(ToolsContainer::class)),
            new PromptsProcedure($never(PromptsContainer::class)),
            new ResourcesProcedure($never(ResourcesContainer::class)),
            new SubscriptionsProcedure(new InMemoryNotificationEmitter()),
            new CompletionProcedure($never(CompletionProvider::class)),
        ] as $procedure) {
            $services[$procedure::class] = $procedure;
        }
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => isset($services[$id]));
        $container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id]);

        return new McpServer(new McpProtocol(
            $services[ServerProcedure::class],
            $services[ToolsProcedure::class],
            $services[PromptsProcedure::class],
            $services[ResourcesProcedure::class],
            $container,
            $services[SubscriptionsProcedure::class],
            $services[CompletionProcedure::class]
        ), new RequestFactory());
    }
}
