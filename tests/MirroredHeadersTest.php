<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Contract\SchemaAwareClass;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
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
 * Sends "tools/call" requests over HTTP whose `Mcp-Name` and `Mcp-Param-*` headers match, or
 * do not match, the body.
 */
class MirroredHeadersTest extends TestCase
{
    private const array SCHEMA = [
        'type' => 'object',
        'properties' => [
            'region' => ['type' => 'string', 'x-mcp-header' => 'Region'],
            'size' => ['type' => 'integer', 'x-mcp-header' => 'Size'],
            'dry' => ['type' => 'boolean', 'x-mcp-header' => 'Dry'],
            'plain' => ['type' => 'string'],
            'db' => ['type' => 'object', 'properties' => [
                'tenant' => ['type' => 'string', 'x-mcp-header' => 'Tenant'],
            ]],
        ],
    ];

    /**
     * @return array<string, array{array, array<string, string>}> Arguments and their headers.
     */
    public static function matching(): array
    {
        return [
            'nothing annotated' => [['plain' => 'x'], []],
            'no arguments' => [[], []],
            'null' => [['region' => null, 'db' => null], []],
            'nested null' => [['db' => ['tenant' => null]], []],
            'string' => [['region' => 'us-west1'], ['Mcp-Param-Region' => 'us-west1']],
            'other case of the header name' => [['region' => 'a'], ['mcp-param-REGION' => 'a']],
            'empty string' => [['region' => ''], ['Mcp-Param-Region' => '']],
            'non-ASCII' => [['region' => 'Hello, 世界'], ['Mcp-Param-Region' => '=?base64?SGVsbG8sIOS4lueVjA==?=']],
            'padded' => [['region' => ' padded '], ['Mcp-Param-Region' => '=?base64?IHBhZGRlZCA=?=']],
            'newline' => [['region' => "line1\nline2"], ['Mcp-Param-Region' => '=?base64?bGluZTEKbGluZTI=?=']],
            'looks encoded' => [
                ['region' => '=?base64?literal?='],
                ['Mcp-Param-Region' => '=?base64?PT9iYXNlNjQ/bGl0ZXJhbD89?='],
            ],
            'needlessly encoded' => [['region' => 'a'], ['Mcp-Param-Region' => '=?base64?YQ==?=']],
            'other markers are literal' => [['region' => '=?BASE64?YQ==?='], ['Mcp-Param-Region' => '=?BASE64?YQ==?=']],
            'integer' => [['size' => 42], ['Mcp-Param-Size' => '42']],
            'integer with a fraction of zero' => [['size' => 42], ['Mcp-Param-Size' => '42.0']],
            'zero' => [['size' => 0], ['Mcp-Param-Size' => '-0']],
            'negative' => [['size' => -7], ['Mcp-Param-Size' => '-7']],
            'true' => [['dry' => true], ['Mcp-Param-Dry' => 'true']],
            'false' => [['dry' => false], ['Mcp-Param-Dry' => 'false']],
            'nested' => [['db' => ['tenant' => 'a']], ['Mcp-Param-Tenant' => 'a']],
            'unknown header' => [['plain' => 'x'], ['Mcp-Param-Other' => 'y']],
        ];
    }

    #[DataProvider('matching')]
    public function testMatchingHeadersAreAccepted(array $arguments, array $headers): void
    {
        $response = $this->call($arguments, $headers);

        self::assertSame(200, $response['status'], json_encode($response));
        self::assertSame('ran', $response['body']['result']['content'][0]['text']);
    }

    /**
     * @return array<string, array{array, array<string, string>}> Arguments and wrong headers.
     */
    public static function contradicting(): array
    {
        return [
            'missing' => [['region' => 'us'], []],
            'missing for an empty string' => [['region' => ''], []],
            'missing for false' => [['dry' => false], []],
            'missing for a nested value' => [['db' => ['tenant' => 'a']], []],
            'different' => [['region' => 'us'], ['Mcp-Param-Region' => 'eu']],
            'different case' => [['region' => 'us'], ['Mcp-Param-Region' => 'US']],
            'different once decoded' => [['region' => 'us'], ['Mcp-Param-Region' => '=?base64?ZXU=?=']],
            'not encoded although it must be' => [['region' => 'ü'], ['Mcp-Param-Region' => 'ü']],
            'invalid base64' => [['region' => 'us'], ['Mcp-Param-Region' => '=?base64?*?=']],
            'base64 without padding' => [['region' => 'a'], ['Mcp-Param-Region' => '=?base64?YQ?=']],
            'base64 of invalid UTF-8' => [['region' => 'a'], ['Mcp-Param-Region' => '=?base64?/w==?=']],
            'sent for an absent parameter' => [[], ['Mcp-Param-Region' => 'us']],
            'sent for null' => [['region' => null], ['Mcp-Param-Region' => 'null']],
            'other number' => [['size' => 42], ['Mcp-Param-Size' => '42.5']],
            'not a number' => [['size' => 0], ['Mcp-Param-Size' => 'x']],
            // Equal as floats.
            'large integers' => [['size' => 9007199254740993], ['Mcp-Param-Size' => '9007199254740992']],
            'boolean as a number' => [['dry' => true], ['Mcp-Param-Dry' => '1']],
            'list' => [['region' => ['us']], ['Mcp-Param-Region' => 'us']],
            'sent twice' => [['region' => 'us, eu'], ['Mcp-Param-Region' => ['us', 'eu']]],
            'sent twice with the same value' => [['region' => 'us'], ['Mcp-Param-Region' => ['us', 'us']]],
        ];
    }

    #[DataProvider('contradicting')]
    public function testContradictingHeadersAreRejectedBeforeTheToolRuns(array $arguments, array $headers): void
    {
        $response = $this->call($arguments, $headers);

        self::assertSame(400, $response['status'], json_encode($response));
        self::assertSame(-32020, $response['body']['error']['code']);
        self::assertStringStartsWith('Header mismatch: ', $response['body']['error']['message']);
        self::assertSame(1, $response['body']['id']);
    }

    public function testTheListedSchemaCountsForASchemaAwareTool(): void
    {
        $tools = $this->createStub(ToolsContainer::class);
        $tools->method('get')->willReturn($this->schemaAwareTool('Own'));
        $tools->method('list')->willReturn([['name' => 'tool', 'inputSchema' => self::SCHEMA]]);

        self::assertSame(400, $this->call(['region' => 'us'], ['Mcp-Param-Region' => 'eu'], $tools)['status']);
        self::assertSame(200, $this->call(['region' => 'us'], ['Mcp-Param-Region' => 'us'], $tools)['status']);
    }

    public function testTheOwnSchemaCountsForAToolThatIsNotListed(): void
    {
        $tools = $this->createStub(ToolsContainer::class);
        $tools->method('get')->willReturn($this->schemaAwareTool('Own'));
        $tools->method('list')->willReturn([]);

        self::assertSame(400, $this->call(['region' => 'us'], [], $tools)['status']);
        self::assertSame(200, $this->call(['region' => 'us'], ['Mcp-Param-Own' => 'us'], $tools)['status']);
    }

    #[TestWith([['us']])]
    #[TestWith([['0' => 'us', 'plain' => 'x']])]
    public function testArgumentsCannotAvoidTheCheckByTheirPosition(array $arguments): void
    {
        $response = $this->call($arguments, []);

        self::assertSame(400, $response['status']);
        self::assertSame(-32020, $response['body']['error']['code']);
    }

    public function testADescriptorThatCannotBeEncodedIsNotSkipped(): void
    {
        $tools = $this->createStub(ToolsContainer::class);
        $tools->method('get')->willReturn(static fn (string $region): string => 'ran');
        $tools->method('list')->willReturn([
            (object) ['name' => 'tool', 'description' => "\xff", 'inputSchema' => self::SCHEMA],
        ]);

        $response = $this->call(['region' => 'us'], [], $tools, logger: new RecordingLogger());

        self::assertSame(-32603, $response['body']['error']['code']);
    }

    /**
     * @return array<string, array{array, string}> The name in the body, and a header that must not
     *                                             match it.
     */
    public static function namesThatAreNotStrings(): array
    {
        return [
            'by position' => [['0' => 'tool'], '=?base64??='],
            'number' => [['name' => 42], '042'],
            'same number' => [['name' => 42], '42'],
            'boolean' => [['name' => true], 'true'],
        ];
    }

    #[DataProvider('namesThatAreNotStrings')]
    public function testANameThatIsNotAStringMatchesNoHeader(array $name, string $header): void
    {
        $message = json_decode($this->message([], 'tool'), true);
        unset($message['params']['name']);
        $message['params'] = $name + $message['params'];

        $response = $this->call([], ['Mcp-Name' => $header], message: json_encode($message));

        self::assertSame(400, $response['status']);
        self::assertSame(-32020, $response['body']['error']['code']);
    }

    private function schemaAwareTool(string $header): SchemaAwareClass
    {
        $tool = new class implements SchemaAwareClass {
            public static string $header = '';

            public function __invoke(string $region): string
            {
                return 'ran';
            }

            public static function getInputSchema(): array
            {
                return ['type' => 'object', 'properties' => [
                    'region' => ['type' => 'string', 'x-mcp-header' => self::$header],
                ]];
            }

            public static function getOutputSchema(): array
            {
                return [];
            }
        };
        $tool::$header = $header;

        return $tool;
    }

    /**
     * As in an asynchronous host: the first request waits while the application works, and the
     * second one runs to its end meanwhile.
     */
    #[TestWith(['b', 400])]
    #[TestWith(['a', 200])]
    public function testACallIsCheckedWhenAnotherOneEndsMeanwhile(string $header, int $status): void
    {
        $tools = $this->createStub(ToolsContainer::class);
        $tools->method('list')->willReturn([['name' => 'tool', 'inputSchema' => self::SCHEMA]]);
        $tools->method('get')->willReturnCallback(static function (): \Closure {
            if (\Fiber::getCurrent() !== null) {
                \Fiber::suspend();
            }

            return static fn (string $region): string => 'ran';
        });
        $server = $this->server($tools);
        $other = clone $server; // With the same McpProtocol.

        $first = new \Fiber(
            fn (): array => $this->call(['region' => 'a'], ['Mcp-Param-Region' => $header], server: $server)
        );
        $first->start();
        self::assertSame(200, $this->call(['region' => 'c'], ['Mcp-Param-Region' => 'c'], server: $other)['status']);
        $first->resume();

        self::assertTrue($first->isTerminated());
        self::assertSame($status, $first->getReturn()['status']);
    }

    public function testTheSchemaIsFoundOnALaterPage(): void
    {
        $pages = [
            [['name' => 'a', 'inputSchema' => []]],
            [(object) ['name' => 'tool', 'inputSchema' => (object) self::SCHEMA]],
            [],
        ];
        $tools = $this->createStub(ToolsContainer::class);
        $tools->method('get')->willReturn(static fn (string $region): string => 'ran');
        $tools->method('list')->willReturnCallback(
            static fn (string $cursor): array => $pages[(int) explode('|', base64_decode($cursor))[1] - 1]
        );

        self::assertSame(400, $this->call(['region' => 'us'], [], $tools)['status']);
    }

    public function testAToolThatIsNotListedHasNoHeaders(): void
    {
        $tools = $this->createStub(ToolsContainer::class);
        $tools->method('get')->willReturn(static fn (string $region): string => 'ran');
        // Ignores the cursor, so the search has to notice that the page repeats.
        $tools->method('list')->willReturn([['name' => 'other', 'inputSchema' => self::SCHEMA]]);

        self::assertSame(200, $this->call(['region' => 'us'], [], $tools)['status']);
    }

    public function testACallIsNotRunUncheckedWhenTheToolsCannotBeListed(): void
    {
        $tools = $this->createStub(ToolsContainer::class);
        $tools->method('get')->willReturn(static fn (string $region): string => 'ran');
        $tools->method('list')->willThrowException(new \RuntimeException('db at 10.0.3.7 down'));
        $logger = new RecordingLogger();

        $response = $this->call(['region' => 'us'], [], $tools, logger: $logger);

        self::assertSame(-32603, $response['body']['error']['code']);
        self::assertStringNotContainsString('10.0.3.7', json_encode($response));
        self::assertCount(1, $logger->records);
    }

    public function testAnnotationsOutsideOfPropertiesAreNotFollowed(): void
    {
        $annotated = ['type' => 'string', 'x-mcp-header' => 'Region'];
        $tools = $this->tools(['type' => 'object', 'properties' => [
            'region' => ['anyOf' => [$annotated], 'items' => $annotated],
            'size' => ['type' => 'integer', 'x-mcp-header' => 'not a token'],
        ]]);

        self::assertSame(200, $this->call(['region' => 'us', 'size' => 1], [], $tools)['status']);
    }

    public function testStdioDoesNotExpectHeaders(): void
    {
        $input = fopen('php://memory', 'w+');
        fwrite($input, $this->message(['region' => 'us'], 'tool') . "\n");
        rewind($input);
        $output = fopen('php://memory', 'w+');
        $server = $this->server($this->tools());
        // Also after the same server has handled an HTTP request.
        $this->call(['region' => 'us'], [], server: $server);

        $server->withTransport(new StdioTransport($input, $output))->serve(new Server('test', '1.0.0'));

        rewind($output);
        self::assertArrayHasKey('result', json_decode(stream_get_contents($output), true));
    }

    /**
     * @return array<string, array{string, string, int}> Tool name, header value and status.
     */
    public static function names(): array
    {
        return [
            'encoded' => ['търси', '=?base64?' . base64_encode('търси') . '?=', 200],
            'encoded plain name' => ['tool', '=?base64?dG9vbA==?=', 200],
            'encoded, but another' => ['търси', '=?base64?dG9vbA==?=', 400],
            'not encoded although it must be' => ['търси', 'търси', 400],
            'invalid encoding' => ['tool', '=?base64?dG9vbA?=', 400],
        ];
    }

    #[DataProvider('names')]
    public function testTheNameIsDecodedBeforeItIsCompared(string $name, string $header, int $status): void
    {
        $response = $this->call([], ['Mcp-Name' => $header], name: $name);

        self::assertSame($status, $response['status']);
        self::assertSame($status === 200 ? null : -32020, $response['body']['error']['code'] ?? null);
    }

    public function testTheNameMustNotBeSentTwice(): void
    {
        $response = $this->call([], ['Mcp-Name' => ['a', 'b']], name: 'a, b');

        self::assertSame(400, $response['status']);
        self::assertSame(-32020, $response['body']['error']['code']);
    }

    private function tools(array $schema = self::SCHEMA): ToolsContainer
    {
        $tools = $this->createStub(ToolsContainer::class);
        $tools->method('get')->willReturn(
            static fn (mixed $region = null, mixed $size = null, mixed $dry = null, mixed $plain = null, mixed $db = null): string => 'ran'
        );
        $tools->method('list')->willReturn([['name' => 'tool', 'inputSchema' => $schema]]);

        return $tools;
    }

    private function server(ToolsContainer $tools, ?RecordingLogger $logger = null): McpServer
    {
        $procedure = new ToolsProcedure($tools, logger: $logger);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturn($procedure);

        return new McpServer(new McpProtocol(null, $procedure, null, null, $container), new RequestFactory());
    }

    private function message(array $arguments, string $name): string
    {
        return json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => $name,
            'arguments' => $arguments,
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => [],
            ],
        ]]);
    }

    /**
     * @return array{status: int, body: array}
     */
    private function call(
        array $arguments,
        array $headers,
        ?ToolsContainer $tools = null,
        string $name = 'tool',
        ?RecordingLogger $logger = null,
        ?McpServer $server = null,
        ?string $message = null
    ): array {
        $transport = new HttpTransport(new HttpRequest('POST', 'http://localhost/mcp', $headers + [
            'Content-Type' => 'application/json',
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => $name,
        ], $message ?? $this->message($arguments, $name)), new HttpResponse());
        $server ??= $this->server($tools ?? $this->tools(), $logger);
        $server->withTransport($transport)->handle(new Server('test', '1.0.0'));

        return [
            'status' => $transport->getOutput()->getStatusCode(),
            'body' => json_decode((string) $transport->getOutput()->getBody(), true),
        ];
    }
}
