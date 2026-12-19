<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Contract\Transport;
use Alcedo\Rml\McpServer\Exception\ProcedureException;
use Alcedo\Rml\McpServer\McpErrorCodes;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Notification\InMemoryNotificationEmitter;
use Alcedo\Rml\McpServer\Procedures\CompletionProcedure;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\CompletionProvider;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Checks which error codes reach the client, through the real server and JSON-RPC library.
 */
class ErrorCodesTest extends TestCase
{
    private const array META = [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => [],
    ];

    /**
     * @return array<string, array{int, int}> The code, and the one sent instead.
     */
    public static function codes(): array
    {
        return [
            'parse error' => [-32700, -32700],
            'invalid params' => [-32602, -32602],
            'internal error' => [-32603, -32603],
            'header mismatch' => [-32020, -32020],
            'unsupported protocol' => [-32022, -32022],
            'legacy, first' => [-32000, -32000],
            'legacy, last' => [-32019, -32019],
            'application-defined' => [1001, 1001],
            'just above the reserved range' => [-31999, -31999],
            'just below the reserved range' => [-32769, -32769],
            'rate limited' => [McpErrorCodes::RATE_LIMITED->value, -31029],
            'resource not found in earlier versions' => [-32002, -32602],
            'url elicitation in an earlier version' => [-32042, -32603],
            'undefined MCP code' => [-32023, -32603],
            'old rate limit code' => [-32029, -32603],
            'end of the MCP range' => [-32099, -32603],
            'undefined JSON-RPC code' => [-32100, -32603],
            'start of the JSON-RPC range' => [-32768, -32603],
        ];
    }

    #[DataProvider('codes')]
    public function testAnErrorExceptionOfACustomProcedureIsSentWithAnAllowedCode(int $code, int $expected): void
    {
        $error = $this->send('custom/fail', ['code' => $code])['error'];

        self::assertSame(['code' => $expected, 'message' => 'Custom', 'data' => ['a' => 1]], $error);
    }

    #[DataProvider('codes')]
    public function testAnExceptionOfACustomTransportIsSentWithAnAllowedCode(int $code, int $expected): void
    {
        $transport = $this->createStub(Transport::class);
        $transport->method('validateInput')->willThrowException(new ProcedureException('Custom', $code));

        $response = $this->server()->withTransport($transport)->handle(new Server('test', '1.0.0'));

        self::assertSame($expected, $response->error()->code());
        self::assertInstanceOf(ProcedureException::class, $response->error()->originalException());
    }

    /**
     * @return array<string, array{string, array, string}> The method, its parameters and
     *                                                     the reason in the error.
     */
    public static function parametersThatDoNotFit(): array
    {
        return [
            'tools/call without name' => ['tools/call', [], 'The "name" parameter is missing'],
            'tools/call name' => ['tools/call', ['name' => ['x']], 'The "name" parameter has the wrong type'],
            'tools/call arguments' => ['tools/call', ['name' => 'x', 'arguments' => 'y'], 'The "arguments" parameter has the wrong type'],
            'tools/call unknown' => ['tools/call', ['name' => 'x', 'foo' => 1], 'Unknown parameter "foo"'],
            'tools/list cursor' => ['tools/list', ['cursor' => ['x']], 'The "cursor" parameter has the wrong type'],
            'tools/list null cursor' => ['tools/list', ['cursor' => null], 'The "cursor" parameter has the wrong type'],
            'prompts/get without name' => ['prompts/get', [], 'The "name" parameter is missing'],
            'resources/read without uri' => ['resources/read', [], 'The "uri" parameter is missing'],
            'resources/read uri' => ['resources/read', ['uri' => ['a' => 1]], 'The "uri" parameter has the wrong type'],
            'completion/complete ref' => ['completion/complete', ['ref' => 'x', 'argument' => []], 'The "ref" parameter has the wrong type'],
            'subscriptions/listen' => ['subscriptions/listen', ['notifications' => 'x'], 'The "notifications" parameter has the wrong type'],
        ];
    }

    #[DataProvider('parametersThatDoNotFit')]
    public function testParametersThatDoNotFitAreInvalidParams(string $method, array $params, string $reason): void
    {
        self::assertSame(
            ['code' => -32602, 'message' => 'Invalid params', 'data' => ['reason' => $reason]],
            $this->send($method, $params)['error']
        );
    }

    /**
     * @return array<string, array{string, array}> The method and its parameters.
     */
    public static function nestedValuesOfTheWrongType(): array
    {
        $prompt = ['type' => 'ref/prompt', 'name' => 'x'];
        $argument = ['name' => 'a', 'value' => ''];

        return [
            'ref type' => ['completion/complete', ['ref' => ['type' => ['x']], 'argument' => $argument]],
            'ref name' => ['completion/complete', ['ref' => ['name' => ['x']] + $prompt, 'argument' => $argument]],
            'ref title' => ['completion/complete', ['ref' => ['title' => 1] + $prompt, 'argument' => $argument]],
            'ref uri' => ['completion/complete', ['ref' => ['type' => 'ref/resource', 'uri' => ['x']], 'argument' => $argument]],
            'no argument name' => ['completion/complete', ['ref' => $prompt, 'argument' => ['value' => '']]],
            'argument value' => ['completion/complete', ['ref' => $prompt, 'argument' => ['name' => 'a', 'value' => ['x']]]],
            'context' => ['completion/complete', ['ref' => $prompt, 'argument' => $argument, 'context' => ['arguments' => 'x']]],
            'subscribed uris' => ['subscriptions/listen', ['notifications' => ['resourceSubscriptions' => 'x']]],
            'subscribed uri' => ['subscriptions/listen', ['notifications' => ['resourceSubscriptions' => [['x']]]]],
        ];
    }

    #[DataProvider('nestedValuesOfTheWrongType')]
    public function testNestedValuesOfTheWrongTypeAreInvalidParams(string $method, array $params): void
    {
        $error = $this->send($method, $params)['error'];

        self::assertSame(-32602, $error['code']);
        self::assertArrayHasKey('validation_message', $error['data']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function faultsInsideAProcedure(): array
    {
        return array_map(static fn (string $fault): array => [$fault], [
            'internal function' => 'internal',
            'missing argument in a nested call' => 'nested',
            'recursive call' => 'recursive',
            'unknown parameter in a nested call' => 'unknown',
            'return type' => 'return',
        ]);
    }

    #[DataProvider('faultsInsideAProcedure')]
    public function testAFaultInsideAProcedureIsAnInternalError(string $fault): void
    {
        $error = $this->send('custom/fault', ['fault' => $fault])['error'];

        self::assertSame(-32603, $error['code']);
        self::assertSame('Internal error', $error['message']);
    }

    /**
     * @return array<string, array{array, string}> The parameters and the expected reason.
     */
    public static function parametersOfAnAnonymousProcedure(): array
    {
        return [
            'missing' => [[], 'The "a" parameter is missing'],
            'wrong type' => [['a' => ['x']], 'The "a" parameter has the wrong type'],
        ];
    }

    #[DataProvider('parametersOfAnAnonymousProcedure')]
    public function testParametersThatDoNotFitAnAnonymousClassAreInvalidParams(array $params, string $reason): void
    {
        $error = $this->send('custom/anonymous', $params)['error'];

        self::assertSame(-32602, $error['code']);
        self::assertSame($reason, $error['data']['reason']);
    }

    public function testParametersPassedByPositionAfterNamedOnesAreInvalidParams(): void
    {
        $error = $this->send('tools/call', ['name' => 'x', 5 => 'y'])['error'];

        self::assertSame(-32602, $error['code']);
        self::assertSame('The parameters must be passed by name', $error['data']['reason']);
    }

    private function send(string $method, array $params): array
    {
        $input = fopen('php://memory', 'w+');
        fwrite($input, json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params + ['_meta' => self::META],
        ]) . "\n");
        rewind($input);
        $output = fopen('php://memory', 'w+');
        $this->server()->withTransport(new StdioTransport($input, $output))->serve(new Server('test', '1.0.0'));
        rewind($output);

        return json_decode(stream_get_contents($output), true);
    }

    private function server(): McpServer
    {
        $services = [
            FaultyProcedureFixture::class => new FaultyProcedureFixture(),
            'anonymous' => new class {
                public function __invoke(int $a, array $_meta): int
                {
                    return $a;
                }
            },
        ];
        foreach ([
            new ToolsProcedure($this->createStub(ToolsContainer::class)),
            new PromptsProcedure($this->createStub(PromptsContainer::class)),
            new ResourcesProcedure($this->createStub(ResourcesContainer::class)),
            new SubscriptionsProcedure(new InMemoryNotificationEmitter()),
            new CompletionProcedure($this->createStub(CompletionProvider::class)),
        ] as $procedure) {
            $services[$procedure::class] = $procedure;
        }
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => isset($services[$id]));
        $container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id]);

        $protocol = new McpProtocol(
            null,
            $services[ToolsProcedure::class],
            $services[PromptsProcedure::class],
            $services[ResourcesProcedure::class],
            $container,
            $services[SubscriptionsProcedure::class],
            $services[CompletionProcedure::class]
        );
        $protocol->add('custom/anonymous', ['anonymous']);
        $protocol->add('custom/fail', [FaultyProcedureFixture::class, 'fail']);
        $protocol->add('custom/fault', [FaultyProcedureFixture::class, 'fault']);

        return new McpServer($protocol, new RequestFactory());
    }
}

class FaultyProcedureFixture
{
    public function fail(int $code, array $_meta): never
    {
        throw new ErrorException('Custom', $code, data: ['a' => 1]);
    }

    public function fault(string $fault, array $_meta): int
    {
        return match ($fault) {
            'internal' => strlen([]),
            'nested' => $this->needsAnArgument(),
            'recursive' => $this->fault(),
            'unknown' => $this->needsAnArgument(value: 1, other: 2),
            'return' => 'not a number',
        };
    }

    private function needsAnArgument(int $value): int
    {
        return $value;
    }
}
