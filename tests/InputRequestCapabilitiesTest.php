<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\ElicitRequest;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Result\InputRequestsResult;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Tests\Fixtures\InputRequestingPromptFixture;
use Alcedo\Rml\McpServer\Tests\Fixtures\RecordingLogger;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use Nyholm\Psr7\Request as HttpRequest;
use Nyholm\Psr7\Response as HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Sends "tools/call", "resources/read" and "prompts/get" requests whose tool, container or
 * prompt asks for input, with and without the client capabilities that takes.
 */
class InputRequestCapabilitiesTest extends TestCase
{
    /**
     * @return array<string, array{string, string, array, string|null}> The method, the declared
     *     capabilities, the input requests, and the missing capabilities as JSON, if any.
     */
    public static function inputRequests(): array
    {
        $form = ['a' => ElicitRequest::form('Name?', ['type' => 'object', 'properties' => []])];
        $url = ['b' => ElicitRequest::url('Log in', 'https://example.com/login')];
        $noMode = ['c' => ['method' => 'elicitation/create', 'params' => ['message' => 'Name?']]];
        $sampling = ['d' => ['method' => 'sampling/createMessage', 'params' => ['messages' => [], 'maxTokens' => 1]]];
        $tools = ['e' => ['method' => 'sampling/createMessage', 'params' => ['tools' => [], 'maxTokens' => 1]]];
        $choice = ['e' => ['method' => 'sampling/createMessage', 'params' => ['toolChoice' => ['mode' => 'none']]]];
        $roots = ['f' => ['method' => 'roots/list']];
        $cases = [
            'form, nothing declared' => ['{}', $form, '{"elicitation":{"form":{}}}'],
            'form, declared without a mode' => ['{"elicitation":{}}', $form, null],
            'form, declared' => ['{"elicitation":{"form":{}}}', $form, null],
            'form, only url declared' => ['{"elicitation":{"url":{}}}', $form, '{"elicitation":{"form":{}}}'],
            'form, null declared' => ['{"elicitation":null}', $form, '{"elicitation":{"form":{}}}'],
            'form, capabilities of the wrong type' => ['"elicitation"', $form, '{"elicitation":{"form":{}}}'],
            'no mode is a form' => ['{"elicitation":{"url":{}}}', $noMode, '{"elicitation":{"form":{}}}'],
            'url, nothing declared' => ['{"sampling":{}}', $url, '{"elicitation":{"url":{}}}'],
            'url, declared without a mode' => ['{"elicitation":{}}', $url, '{"elicitation":{"url":{}}}'],
            'url, declared' => ['{"elicitation":{"url":{}}}', $url, null],
            'sampling, not declared' => ['{"elicitation":{}}', $sampling, '{"sampling":{}}'],
            'sampling, declared' => ['{"sampling":{}}', $sampling, null],
            'sampling with tools, only sampling declared' => ['{"sampling":{}}', $tools, '{"sampling":{"tools":{}}}'],
            'sampling with a tool choice' => ['{"sampling":{}}', $choice, '{"sampling":{"tools":{}}}'],
            'sampling with tools, declared' => ['{"sampling":{"tools":{}}}', $tools, null],
            'roots, not declared' => ['{}', $roots, '{"roots":{}}'],
            'roots, declared' => ['{"roots":{}}', $roots, null],
            'all missing ones are listed' => [
                '{"roots":{}}',
                $form + $url + $sampling + $tools + $roots,
                '{"elicitation":{"form":{},"url":{}},"sampling":{"tools":{}}}',
            ],
            'one of two is missing' => ['{"elicitation":{}}', $form + $url, '{"elicitation":{"url":{}}}'],
            'only a request state' => ['{}', [], null],
        ];

        $all = [];
        foreach (['tools/call', 'resources/read', 'prompts/get'] as $method) {
            foreach ($cases as $name => $case) {
                $all[$method . ', ' . $name] = [$method, ...$case];
            }
        }

        return $all;
    }

    #[DataProvider('inputRequests')]
    public function testInputIsOnlyRequestedFromAClientThatCanGiveIt(
        string $method,
        string $capabilities,
        array $inputRequests,
        ?string $missing
    ): void {
        $response = $this->send($method, $capabilities, new InputRequestsResult($inputRequests, 'state'));

        if ($missing === null) {
            self::assertSame(200, $response['status'], $response['json']);
            self::assertSame('input_required', json_decode($response['json'])->result->resultType);

            return;
        }

        self::assertSame(400, $response['status'], $response['json']);
        $error = json_decode($response['json'])->error;
        self::assertSame(-32021, $error->code);
        self::assertSame('{"requiredCapabilities":' . $missing . '}', json_encode($error->data));
        self::assertSame(1, json_decode($response['json'])->id);
    }

    public function testTheMessageNamesTheMissingCapabilities(): void
    {
        $result = new InputRequestsResult([
            'a' => ElicitRequest::url('Log in', 'https://example.com/login'),
            'b' => ['method' => 'roots/list'],
        ], '');

        self::assertSame(
            'Server requires client capabilities that were not declared: elicitation (url), roots',
            json_decode($this->send('tools/call', '{}', $result)['json'])->error->message
        );
    }

    #[TestWith(['tools/call'])]
    #[TestWith(['resources/read'])]
    #[TestWith(['prompts/get'])]
    public function testDevelopmentModeKeepsTheMissingCapabilities(string $method): void
    {
        $result = new InputRequestsResult(['a' => ['method' => 'roots/list']], '');

        $response = $this->send($method, '{}', $result, isDevMode: true);

        self::assertEquals((object) ['roots' => (object) []], json_decode($response['json'])->error->data->requiredCapabilities);
    }

    #[TestWith(['tools/call'])]
    #[TestWith(['resources/read'])]
    #[TestWith(['prompts/get'])]
    public function testStdioGivesTheSameError(string $method): void
    {
        $input = fopen('php://memory', 'w+');
        fwrite($input, $this->message($method, '{}') . "\n");
        rewind($input);
        $output = fopen('php://memory', 'w+');

        $this->server(new InputRequestsResult(['a' => ['method' => 'roots/list']], ''))
            ->withTransport(new StdioTransport($input, $output))
            ->serve(new Server('test', '1.0.0'));

        rewind($output);
        self::assertSame(-32021, json_decode(stream_get_contents($output), true)['error']['code']);
    }

    /**
     * @return array<string, array{string, mixed}> The method, and something that is no input request.
     */
    public static function invalidInputRequests(): array
    {
        $cases = [
            'unknown method' => ['method' => 'tools/call'],
            'no method' => ['params' => []],
            'unknown mode' => ['method' => 'elicitation/create', 'params' => ['mode' => 'voice']],
            'elicitation without params' => ['method' => 'elicitation/create'],
            'elicitation with other params' => ['method' => 'elicitation/create', 'params' => 'x'],
            'sampling without params' => ['method' => 'sampling/createMessage'],
            'text' => 'elicitation/create',
            'not encodable' => ['method' => 'roots/list', 'params' => ['x' => "\xff"]],
            'raises an error' => new class implements \JsonSerializable {
                public function jsonSerialize(): never
                {
                    throw new ErrorException('db at 10.0.3.7 down', -32602, data: ['dsn' => '10.0.3.7']);
                }
            },
        ];

        $all = [];
        foreach (['tools/call', 'resources/read', 'prompts/get'] as $method) {
            foreach ($cases as $name => $inputRequest) {
                $all[$method . ', ' . $name] = [$method, $inputRequest];
            }
        }

        return $all;
    }

    #[DataProvider('invalidInputRequests')]
    public function testAnInvalidInputRequestIsTheFaultOfTheServer(string $method, mixed $inputRequest): void
    {
        $logger = new RecordingLogger();
        $capabilities = '{"elicitation":{"form":{},"url":{}},"roots":{},"sampling":{}}';

        $response = $this->send($method, $capabilities, new InputRequestsResult(['a' => $inputRequest], ''), $logger);

        self::assertSame(-32603, json_decode($response['json'])->error->code);
        self::assertStringNotContainsString('10.0.3.7', $response['json']);
        self::assertSame('error', $logger->records[0][0]);
    }

    /**
     * @return array<string, array{mixed}> The same input requests in different forms.
     */
    public static function formsOfInputRequests(): array
    {
        $requests = ['a' => ['method' => 'roots/list']];

        return [
            'array' => [$requests],
            'object' => [(object) $requests],
            'serializable collection' => [new class ($requests) implements \JsonSerializable {
                public function __construct(private array $requests)
                {
                }

                public function jsonSerialize(): array
                {
                    return $this->requests;
                }
            }],
        ];
    }

    #[DataProvider('formsOfInputRequests')]
    public function testAResultClassOfTheApplicationIsCheckedToo(mixed $inputRequests): void
    {
        $result = new readonly class ($inputRequests) extends Result {
            public function __construct(private mixed $inputRequests)
            {
                parent::__construct('input_required', []);
            }

            public function properties(): array
            {
                return ['inputRequests' => $this->inputRequests];
            }
        };

        self::assertSame(400, $this->send('tools/call', '{}', $result)['status']);
        self::assertSame(200, $this->send('tools/call', '{"roots":{}}', $result)['status']);
    }

    public function testAListOfInputRequestsIsSentAsAnObject(): void
    {
        $result = new InputRequestsResult([ElicitRequest::url('Log in', 'https://example.com')], '');

        $response = $this->send('tools/call', '{"elicitation":{"url":{}}}', $result);

        self::assertStringContainsString('"inputRequests":{"0":{"method":"elicitation', $response['json']);
        self::assertSame(400, $this->send('tools/call', '{"elicitation":{}}', $result)['status']);
    }

    #[TestWith(['resources/read'])]
    #[TestWith(['prompts/get'])]
    public function testAnEmptyResultIsTheFaultOfTheServer(string $method): void
    {
        $logger = new RecordingLogger();

        $response = $this->send(
            $method,
            '{}',
            static fn (): Result => new InputRequestsResult([], ''),
            $logger
        );

        self::assertSame(-32603, json_decode($response['json'])->error->code);
        self::assertSame('error', $logger->records[0][0]);
    }

    #[TestWith(['tools/call'])]
    #[TestWith(['resources/read'])]
    public function testAResultThatFailsIsNotBlamedOnInputRequests(string $method): void
    {
        $logger = new RecordingLogger();
        $result = new readonly class ('complete', []) extends Result {
            public function properties(): never
            {
                throw new \RuntimeException('db at 10.0.3.7 down');
            }
        };

        $response = $this->send($method, '{}', $result, $logger);

        self::assertSame(-32603, json_decode($response['json'])->error->code);
        self::assertStringNotContainsString('10.0.3.7', $response['json']);
        self::assertSame('The returned result cannot be serialized', $logger->records[0][1]);
    }

    /**
     * @return array<string, array{mixed, string|null}> The data of an error, and the capabilities
     *                                                  the client is told, if any.
     */
    public static function requiredCapabilities(): array
    {
        return [
            'arrays' => [['requiredCapabilities' => ['roots' => []]], '{"roots":{}}'],
            'objects' => [
                ['requiredCapabilities' => (object) ['elicitation' => (object) ['url' => (object) []]]],
                '{"elicitation":{"url":{}}}',
            ],
            'extension' => [
                ['requiredCapabilities' => ['extensions' => ['com.example/maps' => ['secret' => '10.0.3.7']]]],
                '{"extensions":{"com.example/maps":{}}}',
            ],
            'only what MCP defines' => [
                ['requiredCapabilities' => ['sampling' => ['tools' => [], '10.0.3.7' => []], '10.0.3.7' => []], 'dsn' => '10.0.3.7'],
                '{"sampling":{"tools":{}}}',
            ],
            'unknown' => [['requiredCapabilities' => ['10.0.3.7' => []]], null],
            'extensions without a name' => [['requiredCapabilities' => ['extensions' => []]], null],
            'none' => [[], null],
        ];
    }

    #[DataProvider('requiredCapabilities')]
    public function testAContainerCanReportAMissingCapabilityItself(array $data, ?string $expected): void
    {
        $response = $this->send(
            'resources/read',
            '{}',
            static fn () => throw new ErrorException('db at 10.0.3.7', -32021, data: $data)
        );

        $error = json_decode($response['json'])->error;
        self::assertSame($expected === null ? -32603 : -32021, $error->code);
        self::assertSame($expected === null ? 200 : 400, $response['status']);
        $capabilities = $error->data->requiredCapabilities ?? null;
        self::assertSame($expected, $capabilities ? json_encode($capabilities, JSON_UNESCAPED_SLASHES) : null);
        self::assertStringNotContainsString('10.0.3.7', $response['json']);
    }

    private function server(Result|\Closure $result, ?RecordingLogger $logger = null): McpServer
    {
        $tools = $this->createStub(ToolsContainer::class);
        $run = $result instanceof \Closure ? $result : static fn (): Result => $result;
        $tools->method('get')->willReturn($run);
        $tools->method('list')->willReturn([]);
        $resources = $this->createStub(ResourcesContainer::class);
        $resources->method('read')->willReturnCallback($run);

        $prompts = $this->createStub(PromptsContainer::class);
        $prompts->method('get')->willReturn(new InputRequestingPromptFixture('test', $run));

        $procedures = [
            PromptsProcedure::class => new PromptsProcedure($prompts, $logger),
            ToolsProcedure::class => new ToolsProcedure($tools, logger: $logger),
            ResourcesProcedure::class => new ResourcesProcedure($resources, $logger),
        ];
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => isset($procedures[$id]));
        $container->method('get')->willReturnCallback(static fn (string $id): object => $procedures[$id]);

        return new McpServer(
            new McpProtocol(
                null,
                $procedures[ToolsProcedure::class],
                $procedures[PromptsProcedure::class],
                $procedures[ResourcesProcedure::class],
                $container
            ),
            new RequestFactory()
        );
    }

    private function message(string $method, string $capabilities): string
    {
        return sprintf(
            '{"jsonrpc":"2.0","id":1,"method":"%s","params":{"%s":"file:///a","_meta":{'
            . '"io.modelcontextprotocol/protocolVersion":"2026-07-28",'
            . '"io.modelcontextprotocol/clientCapabilities":%s}}}',
            $method,
            $method === 'resources/read' ? 'uri' : 'name',
            $capabilities
        );
    }

    /**
     * @return array{status: int, json: string}
     */
    private function send(
        string $method,
        string $capabilities,
        Result|\Closure $result,
        ?RecordingLogger $logger = null,
        bool $isDevMode = false
    ): array {
        $transport = new HttpTransport(
            new HttpRequest('POST', '/mcp', [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json, text/event-stream',
                'MCP-Protocol-Version' => '2026-07-28',
                'Mcp-Method' => $method,
                'Mcp-Name' => 'file:///a',
            ], $this->message($method, $capabilities)),
            new HttpResponse()
        );
        $server = $this->server($result, $logger)->withTransport($transport);
        ($isDevMode ? $server->inDevMode() : $server)->handle(new Server('test', '1.0.0'));

        $response = $transport->getOutput();

        return ['status' => $response->getStatusCode(), 'json' => (string) $response->getBody()];
    }
}
