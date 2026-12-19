<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\RateLimit\RateLimit as RateLimitAttribute;
use Alcedo\Rml\McpServer\Contract\ProvideMeta;
use Alcedo\Rml\McpServer\Contract\ProvideRateLimit;
use Alcedo\Rml\McpServer\Contract\RequireMeta;
use Alcedo\Rml\McpServer\Contract\SchemaAwareClass;
use Alcedo\Rml\McpServer\Contract\SelfRateLimited;
use Alcedo\Rml\McpServer\Exception\ToolExecutionException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\McpErrorCodes;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
use Alcedo\Rml\McpServer\Model\MetaAwareTrait;
use Alcedo\Rml\McpServer\Model\MultiRoundTripRequestTrait;
use Alcedo\Rml\McpServer\Model\RequestMetaAwareTrait;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\RateLimit\RateLimitConfig;
use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;
use Alcedo\Rml\McpServer\RateLimit\RateLimitGuard;
use Alcedo\Rml\McpServer\RateLimit\RateLimitStatus;
use Alcedo\Rml\McpServer\RateLimit\ToolOnlyRateLimitKeyResolver;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Result\InputRequestsResult;
use Alcedo\Rml\McpServer\Result\Tool\ListToolsResult;
use Alcedo\Rml\McpServer\Result\Tool\Tool;
use Alcedo\Rml\McpServer\Result\Tool\ToolAnnotations;
use Alcedo\Rml\McpServer\Tests\Fixtures\RecordingLogger;
use Closure;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;
use TypeError;

class ToolsTest extends TestCase
{
    private ToolsContainer&MockObject $repository;

    private ToolsProcedure $procedure;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(ToolsContainer::class);
        $this->procedure = new ToolsProcedure($this->repository, logger: new \Psr\Log\NullLogger());
        $this->procedure->setServer(new Server('test-server', '1.0.0'));
    }

    /**
     * @return array The `_meta` bag every "tools/call" result carries, contributed by the
     *               server set up in {@see self::setUp()}.
     */
    private function expectedServerMeta(): array
    {
        return ['io.modelcontextprotocol/serverInfo' => ['name' => 'test-server', 'version' => '1.0.0']];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testListWrapsTheRepositoryToolsInAResult(): void
    {
        $tools = [['name' => 'search']];
        $this->repository->method('list')->willReturnMap([
            [base64_encode('10|1'), $tools],
            [base64_encode('10|2'), [['name' => 'fetch']]],
        ]);

        $procedure = new ToolsProcedure($this->repository);

        $result = $procedure->list([
            'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
        ]);

        self::assertInstanceOf(ListToolsResult::class, $result);
        self::assertSame([
            'resultType' => 'complete',
            'tools' => $tools,
            'nextCursor' => base64_encode('10|2'),
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->jsonSerialize());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testListForwardsAGivenCursorToTheRepository(): void
    {
        $tools = [['name' => 'search']];
        $this->repository->method('list')->willReturnMap([
            [base64_encode('10|3'), $tools],
            [base64_encode('10|4'), [['name' => 'fetch']]],
        ]);

        $result = $this->procedure->list([], base64_encode('10|3'))->jsonSerialize();

        self::assertSame($tools, $result['tools']);
        self::assertSame(base64_encode('10|4'), $result['nextCursor']);
    }

    /**
     * @return array<string, array{int, int, int}> Tool count, the container's page size,
     *                                             and the expected number of pages.
     */
    public static function pagedContainers(): array
    {
        return [
            'no tools' => [0, 10, 1],
            'one short page' => [3, 10, 1],
            'one full page' => [10, 10, 1],
            'short last page' => [25, 10, 3],
            'full last page' => [20, 10, 2],
            'own smaller page size' => [12, 5, 3],
            'own larger page size' => [60, 25, 3],
        ];
    }

    #[DataProvider('pagedContainers')]
    #[AllowMockObjectsWithoutExpectations]
    public function testFollowingNextCursorListsEveryToolOnceAndEnds(int $count, int $size, int $expectedPages): void
    {
        $all = $count === 0 ? [] : array_map(static fn (int $i): array => ['name' => "tool-$i"], range(1, $count));
        $this->repository->method('list')->willReturnCallback(
            static function (string $cursor) use ($all, $size): array {
                $page = (int) explode('|', base64_decode($cursor))[1];

                return array_slice($all, ($page - 1) * $size, $size);
            }
        );

        $listed = [];
        $cursor = '';
        $pages = 0;
        do {
            $result = $this->procedure->list([], $cursor)->jsonSerialize();
            $listed = [...$listed, ...$result['tools']];
            $cursor = $result['nextCursor'] ?? null;
            $pages++;
        } while ($cursor !== null && $pages < 64);

        self::assertNull($cursor);
        self::assertSame($expectedPages, $pages);
        self::assertSame($all, $listed);
    }

    #[DataProvider('unpagedToolCounts')]
    #[AllowMockObjectsWithoutExpectations]
    public function testListReturnsNoNextCursorWhenTheContainerIgnoresTheCursor(int $count): void
    {
        // New objects on every call, like a container building its descriptors in list().
        $this->repository->method('list')->willReturnCallback(static fn (): array => array_map(
            static fn (int $i): array => ['name' => "tool-$i", 'annotations' => new ToolAnnotations("Tool $i")],
            range(1, $count)
        ));

        $result = $this->procedure->list([])->jsonSerialize();

        self::assertCount($count, $result['tools']);
        self::assertArrayNotHasKey('nextCursor', $result);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function unpagedToolCounts(): array
    {
        return ['fewer than a page' => [1], 'exactly a page' => [10], 'more than a page' => [11]];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testListKeepsThePageWhenLookingAheadFails(): void
    {
        $tools = [['name' => 'search']];
        $this->repository->method('list')->willReturnCallback(
            static fn (string $cursor): array => $cursor === base64_encode('10|1')
                ? $tools
                : throw new ErrorException('DB at 10.0.3.7 is down', -32000)
        );

        $result = $this->procedure->list([])->jsonSerialize();

        self::assertSame($tools, $result['tools']);
        self::assertSame(base64_encode('10|2'), $result['nextCursor']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedCursors(): array
    {
        return [
            'not base64' => ['not-base64!'],
            'falsy string' => ['0'],
            'no separator' => [base64_encode('abc')],
            'non-numeric page' => [base64_encode('10|x')],
            'punctuation page' => [base64_encode('10|!')],
            'non-numeric size' => [base64_encode('x|1')],
            'empty page' => [base64_encode('10|')],
            'empty size' => [base64_encode('|1')],
            'three parts' => [base64_encode('10|1|1')],
            'negative page' => [base64_encode('10|-1')],
            'fractional page' => [base64_encode('10|1.5')],
            'trailing newline' => [base64_encode("10|1\n")],
            'largest integer page' => [base64_encode('10|9223372036854775807')],
            'page beyond the integer range' => [base64_encode('10|99999999999999999999')],
            'size beyond the integer range' => [base64_encode('99999999999999999999|0')],
            'page beyond the float range' => [base64_encode('10|' . str_repeat('9', 400))],
            'size beyond the float range' => [base64_encode(str_repeat('9', 400) . '|1')],
            'offset beyond the integer range' => [base64_encode('10|' . intdiv(PHP_INT_MAX, 10))],
        ];
    }

    #[DataProvider('malformedCursors')]
    public function testListRejectsAMalformedCursorWithoutCallingTheContainer(string $cursor): void
    {
        $this->repository->expects(self::never())->method('list');
        // Any PHP diagnostic would corrupt the stdio stream, so it fails the test.
        set_error_handler(static function (int $level, string $message): never {
            throw new \ErrorException($message, 0, $level);
        });

        try {
            $this->procedure->list([], $cursor);
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame('Invalid params', $exception->getMessage());
            self::assertSame(['cursor' => $cursor], $exception->toError()->data());
        } finally {
            restore_error_handler();
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testListAcceptsTheLastPageWhoseOffsetFitsInAnInteger(): void
    {
        $last = intdiv(PHP_INT_MAX, 10) - 1;
        $this->repository->method('list')->willReturnMap([
            [base64_encode('10|' . $last), [['name' => 'search']]],
            [base64_encode('10|' . ($last + 1)), [['name' => 'fetch']]],
        ]);

        $result = $this->procedure->list([], base64_encode('10|' . $last));

        self::assertSame(base64_encode('10|' . ($last + 1)), $result->jsonSerialize()['nextCursor']);
    }

    public function testListSanitizesAContainerErrorExceptionToItsCode(): void
    {
        $this->repository->expects(self::once())
            ->method('list')
            ->willThrowException(new ErrorException('DB at 10.0.3.7 is down', -32000, data: ['dsn' => 'mysql://app:secret@10.0.3.7/mcp']));
        $logger = new RecordingLogger();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);

        try {
            $procedure->list([], base64_encode('10|2'));
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(-32000, $exception->getCode());
            self::assertSame('Server error', $exception->getMessage());
            self::assertSame(['cursor' => base64_encode('10|2')], $exception->toError()->data());
        }
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0][0]);
        self::assertSame('Tools container raised a protocol error', $logger->records[0][1]);
        self::assertStringContainsString('10.0.3.7', $logger->records[0][2]['exception']->getMessage());
    }

    public function testListTurnsAContainerValidationExceptionIntoAnInvalidParamsError(): void
    {
        $this->repository->expects(self::once())
            ->method('list')
            ->willThrowException(new ValidationException('Cursor 9f2c does not decode: row 18 missing'));
        $logger = new RecordingLogger();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);

        try {
            $procedure->list([], base64_encode('10|7'));
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame('Invalid params', $exception->getMessage());
            self::assertSame(['cursor' => base64_encode('10|7')], $exception->toError()->data());
        }
        self::assertCount(1, $logger->records);
        self::assertSame('info', $logger->records[0][0]);
        self::assertSame('Tools container rejected the request', $logger->records[0][1]);
    }

    public function testListReportsTheClientsEmptyCursorNotTheDerivedFirstPage(): void
    {
        $this->repository->expects(self::once())
            ->method('list')
            ->with(base64_encode('10|1'))
            ->willThrowException(new ErrorException('down', -32000));

        try {
            (new ToolsProcedure($this->repository))->list([]);
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(['cursor' => ''], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetProceduresMapExposesListAndCall(): void
    {
        $server = new Server('default', '1.0.0');
        $procedure = new ToolsProcedure($this->repository);

        self::assertSame([
            'tools/list' => [ToolsProcedure::class, 'list'],
            'tools/call' => [ToolsProcedure::class, 'call'],
        ], $procedure->getProceduresMap($server));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNameAndCapabilities(): void
    {
        $procedure = new ToolsProcedure($this->repository);

        self::assertSame('tools', $procedure->name());
        self::assertSame([], $procedure->capabilities());
    }

    public static function functionNameStringProvider(): array
    {
        return [
            'phpinfo' => ['phpinfo'],
            'date' => ['date'],
            'strtoupper' => ['strtoupper'],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('functionNameStringProvider')]
    public function testCallReturnsAStringToolValueThatNamesAPhpFunctionAsContent(string $value): void
    {
        // A plain string is callable whenever it names a PHP function; it must still
        // be treated as static content, never executed with the client's arguments.
        $this->repository->method('get')->willReturn($value);

        ob_start();
        try {
            $result = $this->procedure->call('search', ['string' => 'hello']);
        } finally {
            $output = ob_get_clean();
        }

        self::assertSame('', $output);
        self::assertEquals([
            'resultType' => 'complete',
            '_meta' => $this->expectedServerMeta(),
            'content' => [new TextContent($value)],
            'isError' => false,
        ], $result->jsonSerialize());
    }

    public static function invokableToolProvider(): array
    {
        return [
            'closure' => [fn (string $q): string => 'closure:' . $q, 'closure:hello'],
            'invokable object' => [new ScalarReturningToolFixture(), 'hello'],
            'instance method pair' => [[new InvokableMethodsToolFixture(), 'instanceRun'], 'instance:hello'],
            'static method on an object pair' => [[new InvokableMethodsToolFixture(), 'staticRun'], 'static:hello'],
            'static method pair' => [[InvokableMethodsToolFixture::class, 'staticRun'], 'static:hello'],
            'first-class static callable' => [InvokableMethodsToolFixture::staticRun(...), 'static:hello'],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('invokableToolProvider')]
    public function testCallStillInvokesUnambiguousCallables(mixed $tool, string $expected): void
    {
        $this->repository->method('get')->willReturn($tool);

        $result = $this->procedure->call('search', ['q' => 'hello']);

        self::assertEquals([new TextContent($expected)], $result->jsonSerialize()['content']);
    }

    public static function magicPairProvider(): array
    {
        return [
            'object pair reachable only via __call' => [[new CallMagicToolFixture(), 'statement']],
            'object pair naming __call itself' => [[new CallMagicToolFixture(), '__call']],
            'class pair naming __callStatic itself' => [[CallStaticToolFixture::class, '__callStatic']],
            'relative parent:: name' => [[InheritingInvokableMethodsToolFixture::class, 'parent::staticRun']],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('magicPairProvider')]
    public function testCallReturnsAMagicOrRelativeMethodPairAsContent(array $pair): void
    {
        CallStaticToolFixture::$called = false;
        CallMagicToolFixture::$called = false;
        $this->repository->method('get')->willReturn($pair);

        $result = $this->procedure->call('search', ['q' => 'DROP TABLE users']);

        self::assertFalse(CallStaticToolFixture::$called);
        self::assertFalse(CallMagicToolFixture::$called);
        self::assertSame($pair, $result->jsonSerialize()['structuredContent']);
    }

    public static function classMethodStringProvider(): array
    {
        return [
            'callable Class::method' => [InvokableMethodsToolFixture::class . '::staticRun'],
            '__callStatic name' => [CallStaticToolFixture::class . '::statement'],
            'not callable' => ['See App\\Docs::usage for details'],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReturnsAStringPairReachingOnlyCallStaticAsContent(): void
    {
        // is_callable() accepts this via __callStatic(), but nothing declares a static
        // "statement" method, so it is list content -- never run.
        CallStaticToolFixture::$called = false;
        $this->repository->method('get')->willReturn([CallStaticToolFixture::class, 'statement']);

        $result = $this->procedure->call('search', ['q' => 'DROP TABLE users']);

        self::assertFalse(CallStaticToolFixture::$called);
        self::assertSame([CallStaticToolFixture::class, 'statement'], $result->jsonSerialize()['structuredContent']);
    }

    public static function shadowedByCallStaticProvider(): array
    {
        return [
            'private static method' => ['hidden'],
            'instance method' => ['instanceOnly'],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('shadowedByCallStaticProvider')]
    public function testCallReturnsAStringPairNamingANonPublicOrNonStaticMethodAsContent(string $method): void
    {
        // Callable only through __callStatic(): the declared method is private or
        // not static, so this pair is content, not a public static tool.
        CallStaticToolFixture::$called = false;
        $this->repository->method('get')->willReturn([CallStaticToolFixture::class, $method]);

        $result = $this->procedure->call('search');

        self::assertFalse(CallStaticToolFixture::$called);
        self::assertSame([CallStaticToolFixture::class, $method], $result->jsonSerialize()['structuredContent']);
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('classMethodStringProvider')]
    public function testCallReturnsAClassMethodShapedStringAsContentEvenWhenCallable(string $value): void
    {
        CallStaticToolFixture::$called = false;
        $this->repository->method('get')->willReturn($value);

        $result = $this->procedure->call('search', ['q' => 'DROP TABLE users']);

        self::assertEquals([new TextContent($value)], $result->jsonSerialize()['content']);
        self::assertFalse(CallStaticToolFixture::$called);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallWrapsAScalarReturnValueInTextContent(): void
    {
        $this->repository->method('get')->willReturn(new ScalarReturningToolFixture());

        $result = $this->procedure->call('search', ['q' => 'hello']);

        self::assertInstanceOf(Tool::class, $result);
        self::assertEquals([
            'resultType' => 'complete',
            '_meta' => $this->expectedServerMeta(),
            'content' => [new TextContent('hello')],
            'isError' => false,
        ], $result->jsonSerialize());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallPassesAContentBlockReturnValueThrough(): void
    {
        $block = new TextContent('explicit');
        $this->repository->method('get')->willReturn(new ContentBlockReturningToolFixture($block));

        $result = $this->procedure->call('search');

        self::assertSame([
            'resultType' => 'complete',
            '_meta' => $this->expectedServerMeta(),
            'content' => [$block],
            'isError' => false,
        ], $result->jsonSerialize());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallTreatsAnArrayReturnValueAsStructuredContent(): void
    {
        $this->repository->method('get')->willReturn(new ArrayReturningToolFixture());

        $result = $this->procedure->call('search');

        self::assertEquals([
            'resultType' => 'complete',
            '_meta' => $this->expectedServerMeta(),
            'content' => [new TextContent(json_encode(['answer' => 42]))],
            'isError' => false,
            'structuredContent' => ['answer' => 42],
        ], $result->jsonSerialize());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReturnsAResultProducedByTheToolDirectly(): void
    {
        $toolResult = new InputRequestsResult([], 'opaque-state');
        $this->repository->method('get')->willReturn(new ResultReturningToolFixture($toolResult));

        $result = $this->procedure->call('search');

        self::assertSame($toolResult, $result);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallStillConsumesTheRateLimitWhenTheToolReturnsAResultDirectly(): void
    {
        // The rate limit is still enforced correctly on this path (the store is
        // consumed) even though the tool's own Result is returned exactly as built,
        // without the rate-limit _meta merged in -- the same pre-existing tradeoff
        // ProvideMeta already makes for a directly-returned Result elsewhere in
        // this codebase (e.g. ResourcesProcedure::read()). This is the accepted,
        // documented limitation, not a gap to close.
        $toolResult = new InputRequestsResult([], 'opaque-state');
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 4, 5));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(5, 60)));
        $this->repository->method('get')->willReturn(new ResultReturningToolFixture($toolResult));

        $result = $procedure->call('search');

        self::assertSame($toolResult, $result);
        self::assertSame(1, $store->consumeCalls);
    }

    public static function toolBodyExceptionProvider(): array
    {
        return [
            'ValidationException from the tool body' => [new ValidationThrowingToolFixture()],
            'ErrorException from the tool body' => [new ErrorExceptionThrowingToolFixture()],
            'container exception from the tool\'s own service lookup' => [new ServiceLocatorFailureToolFixture()],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallDoesNotExposeAModelValidationMessageFromTheToolBody(): void
    {
        // This package's own model constructors throw ValidationException with the
        // offending value -- here an internal URI the tool loaded server-side.
        $this->repository->method('get')->willReturn(new InternalUriValidationToolFixture());

        $result = $this->procedure->call('search');

        $payload = json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES) ?: '';
        self::assertStringNotContainsString('10.0.3.7', $payload);
        self::assertEquals([new TextContent(ToolsProcedure::GENERIC_TOOL_ERROR_MESSAGE)], $result->jsonSerialize()['content']);
    }

    public static function hookErrorExceptionProvider(): array
    {
        return [
            'ProvideMeta::getMeta()' => [new ErrorExceptionMetaToolFixture()],
            'MultiRoundTripRequest::setRequestState()' => [new ErrorExceptionStateToolFixture()],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('hookErrorExceptionProvider')]
    public function testCallSanitizesAnErrorExceptionFromAToolHookToItsCode(object $tool): void
    {
        // A hook may still reject the request with a protocol error of its choosing
        // (here a -32000 server error), but its message and data never reach the
        // client.
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn($tool);

        try {
            $procedure->call('search', requestState: 'state');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32000, $exception->getCode());
            $payload = json_encode($exception->toError()->jsonSerialize(), JSON_UNESCAPED_SLASHES) ?: '';
            self::assertStringNotContainsString('billing.internal', $payload);
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        }
        self::assertSame('Tool code raised a protocol error', (string) $logger->records[0][1]);
        self::assertSame('warning', $logger->records[0][0]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallShowsAToolExecutionExceptionFromASelfRateLimitedCheck(): void
    {
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 2))),
            new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new QuotaRejectingSelfRateLimitedToolFixture());

        $result = $procedure->call('search');

        self::assertEquals([new TextContent('Quota exceeded for this workspace')], $result->jsonSerialize()['content']);
        self::assertTrue($result->jsonSerialize()['isError']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallAsksHasOnlyOnceForAFailedResolutionWithARateLimiter(): void
    {
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 2))),
            new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(2, 60)));
        $this->repository->expects(self::once())->method('has')->willReturn(true);
        $this->repository->method('get')->willThrowException(new RuntimeException('constructor failed'));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallShowsAToolExecutionExceptionFromAContractMethod(): void
    {
        $this->repository->method('get')->willReturn(new ClientFacingMetaFailureToolFixture());

        $result = $this->procedure->call('search');

        self::assertEquals([new TextContent('Quota exceeded for this workspace')], $result->jsonSerialize()['content']);
        self::assertTrue($result->jsonSerialize()['isError']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallShowsAToolExecutionExceptionFromTheContainer(): void
    {
        $this->repository->method('get')->willThrowException(new ToolExecutionException('This tool is disabled for your workspace'));

        $result = $this->procedure->call('search');

        self::assertEquals([new TextContent('This tool is disabled for your workspace')], $result->jsonSerialize()['content']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallNeverWritesAnUnresolvableToolToTheErrorLogFallback(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willThrowException(new \InvalidArgumentException('Invalid service id "../x"'));

        try {
            $procedure->call('../x');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertSame('', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallLogsARegisteredToolThatFailsToResolveToTheErrorLogFallback(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('has')->willReturn(true);
        $this->repository->method('get')->willThrowException(new \PDOException('SQLSTATE[HY000] [2002] db-primary.internal refused'));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertStringContainsString('db-primary.internal', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallTreatsAHasFailureAsAnUnregisteredTool(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('has')->willThrowException(new RuntimeException('has() broke'));
        $this->repository->method('get')->willThrowException(new RuntimeException('get() broke'));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException) {
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertSame('', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallKeepsAContainersValidationExceptionAsInvalidParams(): void
    {
        $this->repository->method('get')->willThrowException(new ValidationException('Tool name "bad name!" is not valid'));

        try {
            $this->procedure->call('bad name!');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INVALID_PARAMS->value, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallNeverWritesAToolHookFailureToTheErrorLogFallback(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new StateRejectingToolFixture());

        try {
            $result = $procedure->call('search', requestState: 'forged-state');
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertEquals([new TextContent(ToolsProcedure::GENERIC_TOOL_ERROR_MESSAGE)], $result->jsonSerialize()['content']);
        self::assertSame('', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReturnsTheToolBodysResultEvenWhenTheLoggerFails(): void
    {
        $procedure = new ToolsProcedure($this->repository, logger: new FailingLoggerFixture());
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new DatabaseFailureToolFixture());

        $result = $procedure->call('search');

        self::assertEquals([new TextContent(ToolsProcedure::GENERIC_TOOL_ERROR_MESSAGE)], $result->jsonSerialize()['content']);
    }

    /**
     * Points error_log at a fresh temp file, failing the test if that cannot be done
     * (so an assertion about what was -- or was not -- written cannot pass vacuously).
     *
     * @return array{0: string, 1: string} The temp file and the previous error_log value.
     */
    private function captureErrorLog(): array
    {
        $log = tempnam(sys_get_temp_dir(), 'mcp-error-log');
        self::assertIsString($log);
        $previous = ini_set('error_log', $log);
        self::assertNotFalse($previous);
        self::assertSame($log, ini_get('error_log'));

        return [$log, (string) $previous];
    }

    private function readAndRemove(string $log): string
    {
        $written = (string) file_get_contents($log);
        unlink($log);

        return $written;
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('toolBodyExceptionProvider')]
    public function testCallReportsAnyNonClientFacingExceptionFromTheToolBodyAsAGenericLoggedResult(object $tool): void
    {
        // Not INVALID_PARAMS / METHOD_NOT_FOUND / the raw message: the tool ran and
        // failed, so it is a tool result -- but only ToolExecutionException is shown.
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn($tool);

        $result = $procedure->call('search');

        self::assertEquals([
            'resultType' => 'complete',
            '_meta' => $this->expectedServerMeta(),
            'content' => [new TextContent(ToolsProcedure::GENERIC_TOOL_ERROR_MESSAGE)],
            'isError' => true,
        ], $result->jsonSerialize());
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0][0]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsAFailingSchemaGetterAsALoggedInternalError(): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new BrokenSchemaToolFixture());

        // A schema getter is static and takes no client input: any failure there is a
        // server fault -- a logged INTERNAL_ERROR, not a soft tool result.
        try {
            $procedure->call('search', ['q' => 'x']);
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        }
        self::assertSame('error', $logger->records[0][0]);
        self::assertStringContainsString('schema-registry.internal', $logger->records[0][2]['exception']->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallNeverWritesAToolBodyExceptionToTheErrorLogFallback(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new DatabaseFailureToolFixture());

        try {
            $result = $procedure->call('search');
        } finally {
            ini_set('error_log', $previous);
        }

        $written = $this->readAndRemove($log);
        self::assertTrue($result->jsonSerialize()['isError']);
        self::assertSame('', $written);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallWrapsAPhpErrorAsAnInternalError(): void
    {
        $this->repository->method('get')->willReturn(new ErrorThrowingToolFixture());

        try {
            $this->procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallDoesNotExposeAPhpErrorsRawMessageToTheClient(): void
    {
        $this->repository->method('get')->willReturn(new InternalDetailErrorThrowingToolFixture());

        try {
            $this->procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            $error = $exception->toError();
            self::assertSame(['tool' => 'search'], $error->data());
            $payload = json_encode($error->jsonSerialize(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
            self::assertStringNotContainsString('/srv/app', $payload);
            self::assertStringNotContainsString('InvoiceService', $payload);
        }
    }

    public static function argumentBindingProvider(): array
    {
        return [
            'unknown named parameter' => [new TypedParameterToolFixture(), ['q' => 'x']],
            'too few arguments' => [new TypedParameterToolFixture(), []],
            'wrong argument type' => [new TypedParameterToolFixture(), ['query' => ['not', 'a', 'string']]],
            'closure wrong argument type' => [fn (string $query): string => $query, ['query' => []]],
            'positional after named' => [new TypedParameterToolFixture(), ['query' => 'a', 0 => 'b']],
            'named overwrites positional' => [new TypedParameterToolFixture(), [0 => 'a', 'query' => 'b']],
            'internal function tool' => [strlen(...), ['string' => []]],
            'internal function argument value' => [str_repeat(...), ['string' => 'x', 'times' => -1]],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsBadArgumentsOfAnAnonymousClassToolAsInvalidParams(): void
    {
        $this->repository->method('get')->willReturn(new class {
            public function __invoke(int $a): int
            {
                return $a;
            }
        });

        $this->expectException(ErrorException::class);
        $this->expectExceptionCode(ErrorCodes::INVALID_PARAMS->value);

        $this->procedure->call('search', ['a' => ['x']]);
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('argumentBindingProvider')]
    public function testCallReportsArgumentsThatDoNotBindAsInvalidParamsWithoutPhpDetails(mixed $tool, array $arguments): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn($tool);

        try {
            $procedure->call('search', $arguments);
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INVALID_PARAMS->value, $exception->getCode());
            self::assertSame(
                ['tool' => 'search', 'validation_message' => "The arguments do not match the tool's parameters"],
                $exception->toError()->data()
            );
        }
        self::assertCount(1, $logger->records);
        self::assertSame('info', $logger->records[0][0]);
    }

    public static function internalFunctionFaultProvider(): array
    {
        return [
            'DivisionByZeroError' => [intdiv(...), ['num1' => 1, 'num2' => 0]],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('internalFunctionFaultProvider')]
    public function testCallReportsAnInternalFunctionToolsOwnFaultAsAnInternalError(\Closure $tool, array $arguments): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn($tool);

        try {
            $procedure->call('search', $arguments);
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        }
        self::assertSame('error', $logger->records[0][0]);
    }

    public static function internalErrorProvider(): array
    {
        return [
            'error thrown by the tool itself' => [new ErrorThrowingToolFixture()],
            'tool-thrown TypeError naming another function' => [new InternalDetailErrorThrowingToolFixture()],
            'internal function misuse inside the tool' => [new InternalFunctionMisuseToolFixture()],
            'nested call with too few arguments' => [new NestedArgumentCountToolFixture()],
            'return type violation' => [new ReturnTypeViolatingToolFixture()],
            'unknown named parameter-like message from the tool' => [new UnknownNamedParameterMessageToolFixture()],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('internalErrorProvider')]
    public function testCallStillReportsAnErrorFromInsideTheToolAsAnInternalError(object $tool): void
    {
        $procedure = new ToolsProcedure($this->repository, logger: new RecordingLoggerFixture());
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn($tool);

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallFallsBackToPhpsErrorLogWithoutALogger(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        // A PHP \Error while resolving a REGISTERED tool keeps the fallback.
        $this->repository->method('has')->willReturn(true);
        $this->repository->method('get')->willThrowException(new \Error(
            'App\\Internal\\Billing\\InvoiceService::charge() failed in /srv/app/src/Tools/ChargeTool.php'
        ));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException) {
        } finally {
            ini_set('error_log', $previous);
        }

        $written = $this->readAndRemove($log);
        self::assertStringContainsString('[tool: search]', $written);
        self::assertStringContainsString('/srv/app', $written);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallEscapesControlCharactersInTheToolNameInTheErrorLogFallback(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository, new RateLimitGuard(new FailingRateLimiterStoreFixture()));
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new FakeNotFoundException('missing'));

        try {
            $procedure->call("x]: ok\nPHP Fatal error: forged [tool: y");
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException) {
        } finally {
            ini_set('error_log', $previous);
        }

        $written = $this->readAndRemove($log);
        self::assertStringContainsString('[tool: x]: ok\\nPHP Fatal error', $written);
        self::assertStringNotContainsString("\nPHP Fatal error: forged", $written);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallEscapesTheWholeEntryIncludingTheExceptionInTheErrorLogFallback(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('has')->willReturn(true);
        $this->repository->method('get')->willThrowException(new \Error("bad query: x\nPHP Fatal error: forged; literal \\n here"));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException) {
        } finally {
            ini_set('error_log', $previous);
        }

        $written = $this->readAndRemove($log);
        // error_log() itself appends exactly one newline: the entry is a single line.
        self::assertSame(1, substr_count(rtrim($written, "\n"), "\n") + 1);
        self::assertStringContainsString('bad query: x\\nPHP Fatal error: forged', $written);
        self::assertStringContainsString('literal \\\\n here', $written);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallNeverWritesABindingErrorToTheErrorLogFallback(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new TypedParameterToolFixture());

        try {
            $procedure->call('search', ['q' => 'x']);
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INVALID_PARAMS->value, $exception->getCode());
        } finally {
            ini_set('error_log', $previous);
        }

        $written = $this->readAndRemove($log);
        self::assertSame('', $written);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallStillThrowsTheSanitizedErrorWhenTheLoggerItselfFails(): void
    {
        $procedure = new ToolsProcedure($this->repository, logger: new FailingLoggerFixture());
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new InternalDetailErrorThrowingToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallLogsALimiterFailureAndStillReportsNotFoundForAnUnresolvableTool(): void
    {
        $logger = new FailingLoggerFixture();
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new FailingRateLimiterStoreFixture()),
            $logger
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new FakeNotFoundException('missing'));

        try {
            $procedure->call('serch');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::METHOD_NOT_FOUND->value, $exception->getCode());
        }
        // the limiter failure, then the not-found at info
        self::assertSame(2, $logger->calls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallLogsAPhpErrorsDetailsServerSide(): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new InternalDetailErrorThrowingToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException) {
        }

        self::assertCount(1, $logger->records);
        [$level, , $context] = $logger->records[0];
        self::assertSame('error', $level);
        self::assertSame('search', $context['tool']);
        self::assertInstanceOf(TypeError::class, $context['exception']);
        self::assertStringContainsString('/srv/app', $context['exception']->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallLogsARateLimiterFailureServerSide(): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new FailingRateLimiterStoreFixture()),
            $logger
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willReturn(new ScalarReturningToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException) {
        }

        self::assertCount(1, $logger->records);
        self::assertStringContainsString('secret', $logger->records[0][2]['exception']->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallWrapsAContainerExceptionAsAMethodNotFoundError(): void
    {
        $this->repository->method('get')->willThrowException(new FakeContainerException('missing'));

        try {
            $this->procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::METHOD_NOT_FOUND->value, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsAContainerExceptionForARegisteredToolAsALoggedInternalError(): void
    {
        // E.g. PHP-DI's DependencyException wrapping a constructor's database error:
        // the tool exists, it just could not be built.
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('has')->willReturn(true);
        $this->repository->method('get')->willThrowException(new FakeContainerException('PDO: db-primary.internal refused'));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertStringContainsString('db-primary.internal', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallKeepsTheIntegerRetryHintsOfAToolsOwnRateLimitedError(): void
    {
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 2))),
            new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new OwnRateLimitedErrorToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(McpErrorCodes::RATE_LIMITED->value, $exception->getCode());
            self::assertSame(
                ['tool' => 'search', 'limit' => 10, 'retryAfterSeconds' => 30],
                $exception->toError()->data()
            );
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallNeverWritesAToolsOwnRateLimitCheckFailureToTheErrorLogFallback(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 2)))
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new TenantRejectingSelfRateLimitedToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertSame('', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallKeepsTheErrorLogFallbackForAStoreOutageUnderAProvideRateLimitTool(): void
    {
        // The tool only supplies its config; the STORE then fails -- a server fault.
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository, new RateLimitGuard(new FailingRateLimiterStoreFixture()));
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new RateLimitProvidingToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertStringContainsString('Rate limit enforcement failed', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallLogsAProvideRateLimitHookFailureToTheConfiguredLoggerOnly(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 2)))
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new FailingRateLimitProvidingToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException) {
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertSame('', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsARegisteredToolsConstructorValidationFailureAsALoggedInternalError(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('has')->willReturn(true);
        $this->repository->method('get')->willThrowException(new ValidationException('Invalid URI "http://10.0.3.7/internal"'));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertStringContainsString('10.0.3.7', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallTreatsAStoresErrorExceptionAsALimiterFailureNotAToolsError(): void
    {
        // A store built on an RPC client throws ErrorException(-32602): that is an
        // outage, not the client's invalid params, and keeps the error_log() fallback.
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository, new RateLimitGuard(new ErrorExceptionThrowingStoreFixture()));
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willReturn(new ScalarReturningToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertStringContainsString('Rate limit enforcement failed', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsAContainerExceptionFromAHookAfterResolutionAsAHookFailure(): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new ServiceLookupMetaToolFixture());

        $result = $procedure->call('search');

        self::assertEquals([new TextContent(ToolsProcedure::GENERIC_TOOL_ERROR_MESSAGE)], $result->jsonSerialize()['content']);
        self::assertTrue($result->jsonSerialize()['isError']);
        self::assertSame('Tool hook or contract method failed', (string) $logger->records[0][1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsAValidationExceptionFromGetMetaAsALoggedInternalError(): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new ValidationRejectingMetaToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        }
        self::assertSame('Tool meta could not be built', (string) $logger->records[0][1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallLogsANotFoundToolToTheConfiguredLoggerAtInfo(): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willThrowException(new FakeNotFoundException('missing'));

        try {
            $procedure->call('serch');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::METHOD_NOT_FOUND->value, $exception->getCode());
        }
        self::assertSame('info', $logger->records[0][0]);
        self::assertSame('Tool not found', (string) $logger->records[0][1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallLogsARegisteredToolsConstructionErrorExceptionAtErrorAndKeepsItsCode(): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('has')->willReturn(true);
        $this->repository->method('get')->willThrowException(new ErrorException('upstream http://billing.internal down', -32000));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32000, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        }

        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0][0]);
        self::assertSame('Registered tool could not be built', (string) $logger->records[0][1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallTreatsAnErrorExceptionFromADependencyOfTheToolsOwnCheckAsTheToolsCode(): void
    {
        // Raised under the tool's own checkRateLimit() -- here by its quota client --
        // so it is the tool's code: sanitized to its code, logged to a configured logger
        // only (it runs on client input), never to the error_log() fallback.
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 2)))
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new QuotaClientSelfRateLimitedToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INVALID_PARAMS->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertSame('', $this->readAndRemove($log));
    }

    public static function hookPhpErrorProvider(): array
    {
        return [
            'PHP \\Error from a hook after resolution' => [false],
            'PHP \\Error for an unregistered name' => [true],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('hookPhpErrorProvider')]
    public function testCallNeverWritesAClientTriggerablePhpErrorToTheErrorLogFallback(bool $fromResolution): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        if ($fromResolution) {
            $this->repository->method('get')->willThrowException(new \Error('Class "" not found'));
        } else {
            $this->repository->method('get')->willReturn(new ErrorRaisingMetaToolFixture('crafted state broke a typed property'));
        }

        try {
            $procedure->call('made-up');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertSame('', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallKeepsTheRetryHintsOfARateLimitedErrorBuiltByAnotherClass(): void
    {
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 2))),
            new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new HelperClassRateLimitedToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(McpErrorCodes::RATE_LIMITED->value, $exception->getCode());
            self::assertSame(['tool' => 'search', 'retryAfterSeconds' => 5], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallNeverWritesAToolBodyPhpErrorToTheErrorLogFallback(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(fn (int $a, int $b): int => intdiv($a, $b));

        try {
            $procedure->call('search', ['a' => 1, 'b' => 0]);
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertSame('', $this->readAndRemove($log));
    }

    public static function ownRateLimitErrorProvider(): array
    {
        return [
            'built by a factory' => [new FactoryErrorSelfRateLimitedToolFixture()],
            'thrown by a helper of the tool' => [new HelperErrorSelfRateLimitedToolFixture()],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('ownRateLimitErrorProvider')]
    public function testCallKeepsTheCodeOfAToolsOwnRateLimitErrorHoweverItIsBuilt(object $tool): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 2)))
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn($tool);

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INVALID_PARAMS->value, $exception->getCode());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertSame('', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallNeverWritesAContainerChosenErrorForARegisteredToolToTheFallback(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('has')->willReturn(true);
        $this->repository->method('get')->willThrowException(new ErrorException('disabled', ErrorCodes::INVALID_PARAMS->value));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INVALID_PARAMS->value, $exception->getCode());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertSame('', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallDoesNotShowAToolExecutionExceptionFromTheStore(): void
    {
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new ToolExecutionExceptionThrowingStoreFixture()),
            new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new FakeNotFoundException('missing'));

        try {
            $procedure->call('serch');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            // The resolution failure, not the store's message.
            self::assertSame(ErrorCodes::METHOD_NOT_FOUND->value, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallKeepsTheCodeOfAContainerErrorExceptionThatIsAlsoAContainerException(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('has')->willReturn(true);
        $this->repository->method('get')->willThrowException(new ToolDisabledContainerErrorFixture('disabled', ErrorCodes::INVALID_PARAMS->value));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INVALID_PARAMS->value, $exception->getCode());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertSame('', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallKeepsTheErrorLogFallbackForAPhpErrorFromASchemaGetter(): void
    {
        [$log, $previous] = $this->captureErrorLog();
        $procedure = new ToolsProcedure($this->repository);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new ErrorRaisingSchemaToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        } finally {
            ini_set('error_log', $previous);
        }

        self::assertStringContainsString('Tool schema could not be built', $this->readAndRemove($log));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallLogsAToolsOwnRateLimitedDenialAtDebugOnly(): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 2))),
            $logger
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new HelperClassRateLimitedToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(McpErrorCodes::RATE_LIMITED->value, $exception->getCode());
        }
        self::assertCount(1, $logger->records);
        self::assertSame('debug', $logger->records[0][0]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallSanitizesARateLimitedErrorWhoseSubclassSkippedTheParentConstructor(): void
    {
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 2))),
            new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new UninitializedQuotaErrorToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(McpErrorCodes::RATE_LIMITED->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallStillLogsAnUpstreamRateLimitedErrorFromTheToolBody(): void
    {
        // A dependency throttling the tool is not a denial passed to the client (the
        // client gets the generic result), so operators must still see it.
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(fn () => throw new ErrorException('quota exceeded at billing.internal', McpErrorCodes::RATE_LIMITED->value));

        $result = $procedure->call('search');

        self::assertTrue($result->jsonSerialize()['isError']);
        self::assertCount(1, $logger->records);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReplacesTheResourceNotFoundCodeOfEarlierMcpVersions(): void
    {
        $this->repository->method('get')->willThrowException(new ErrorException('x', -32002));

        try {
            $this->procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame('Invalid params', $exception->getMessage());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallShowsAToolExecutionExceptionFromASchemaGetter(): void
    {
        $this->repository->method('get')->willReturn(new ClientFacingSchemaToolFixture());

        $result = $this->procedure->call('search');

        self::assertEquals([new TextContent('This tool is being upgraded, try again shortly')], $result->jsonSerialize()['content']);
        self::assertTrue($result->jsonSerialize()['isError']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsAFailureBuildingTheToolsSchemaAsAnInternalError(): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new InvalidSchemaBuildingToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        }
        self::assertSame('Tool schema could not be built', (string) $logger->records[0][1]);
        self::assertSame('error', $logger->records[0][0]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReturnsAGenericErrorResultForAGenericException(): void
    {
        $this->repository->method('get')->willReturn(new GenericExceptionThrowingToolFixture());

        $result = $this->procedure->call('search');

        self::assertEquals([
            'resultType' => 'complete',
            '_meta' => $this->expectedServerMeta(),
            'content' => [new TextContent(ToolsProcedure::GENERIC_TOOL_ERROR_MESSAGE)],
            'isError' => true,
        ], $result->jsonSerialize());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallDoesNotExposeAnExceptionsRawMessageButLogsIt(): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new DatabaseFailureToolFixture());

        $result = $procedure->call('search');

        $payload = json_encode($result->jsonSerialize(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
        self::assertStringNotContainsString('10.0.3.7', $payload);
        self::assertStringNotContainsString('SQLSTATE', $payload);
        self::assertTrue($result->jsonSerialize()['isError']);
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0][0]);
        self::assertSame('search', $logger->records[0][2]['tool']);
        self::assertStringContainsString('10.0.3.7', $logger->records[0][2]['exception']->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReturnsAToolExecutionExceptionsMessageAsTheErrorResult(): void
    {
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new ClientFacingFailureToolFixture());

        $result = $procedure->call('search');

        self::assertEquals([
            'resultType' => 'complete',
            '_meta' => $this->expectedServerMeta(),
            'content' => [new TextContent('No results for that query; try a broader term.')],
            'isError' => true,
        ], $result->jsonSerialize());
        self::assertSame([], $logger->records);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsAPlainExceptionFromTheContainerAsALoggedInternalError(): void
    {
        // Not a ContainerExceptionInterface, but still a failure to RESOLVE the tool:
        // a protocol error, with the message withheld and logged.
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willThrowException(new RuntimeException('redis://:secret@cache:6379 unreachable'));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        }
        self::assertCount(1, $logger->records);
        self::assertStringContainsString('secret', $logger->records[0][2]['exception']->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsAToolThrownErrorExceptionAsASoftErrorResultWithoutItsMessage(): void
    {
        // A tool execution error belongs in the result (isError: true), per MCP --
        // even when the tool throws this package's own ErrorException, whose message
        // may come from a dependency (e.g. a JSON-RPC client) and is withheld.
        $this->repository->method('get')->willReturn(new ErrorExceptionThrowingToolFixture());

        $result = $this->procedure->call('search');

        self::assertEquals([
            'resultType' => 'complete',
            '_meta' => $this->expectedServerMeta(),
            'content' => [new TextContent(ToolsProcedure::GENERIC_TOOL_ERROR_MESSAGE)],
            'isError' => true,
        ], $result->jsonSerialize());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallHonorsTheCodeOfAnErrorExceptionThrownDuringResolutionButNotItsMessageOrData(): void
    {
        // A container may still choose the JSON-RPC code a resolution failure surfaces
        // (rather than a generic METHOD_NOT_FOUND) -- but get() also constructs the
        // tool, whose dependencies may throw ErrorException with internal details, so
        // only the code survives.
        $this->repository->method('get')->willThrowException(
            new ErrorException('upstream http://billing.internal:9000 down', ErrorCodes::INVALID_PARAMS->value, data: ['url' => 'http://billing.internal:9000'])
        );

        try {
            $this->procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INVALID_PARAMS->value, $exception->getCode());
            self::assertSame('Invalid params', $exception->getMessage());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        }
    }

    public static function sanitizedCodeProvider(): array
    {
        return [
            'standard JSON-RPC code' => [ErrorCodes::METHOD_NOT_FOUND->value, ErrorCodes::METHOD_NOT_FOUND->value, 'Method not found'],
            'legacy server code' => [-32000, -32000, 'Server error'],
            'undefined reserved code' => [-32050, ErrorCodes::INTERNAL_ERROR->value, 'Internal error'],
            'resource not found in earlier MCP versions' => [-32002, ErrorCodes::INVALID_PARAMS->value, 'Invalid params'],
            'MCP code' => [McpErrorCodes::RATE_LIMITED->value, McpErrorCodes::RATE_LIMITED->value, 'Rate limit exceeded for tool "search"'],
            'arbitrary code' => [500, ErrorCodes::INTERNAL_ERROR->value, 'Internal error'],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('sanitizedCodeProvider')]
    public function testCallSanitizesAToolCodeErrorExceptionToItsCodeOnly(int $thrown, int $expected, string $message): void
    {
        $this->repository->method('get')->willThrowException(new ErrorException('secret detail', $thrown, data: ['secret' => 1]));

        try {
            $this->procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame($expected, $exception->getCode());
            self::assertSame($message, $exception->getMessage());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsAnUnsupportedInputSchemaAsTheServersFault(): void
    {
        $this->assertSchemaIsReported(['$schema' => 'http://json-schema.org/draft-04/schema#'], []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsAnUnsupportedOutputSchemaAsTheServersFault(): void
    {
        $this->assertSchemaIsReported([], ['$schema' => 'http://json-schema.org/draft-04/schema#']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsABrokenPartOfTheInputSchemaThatTheCallDoesNotTouchAsTheServersFault(): void
    {
        $this->assertSchemaIsReported(
            ['type' => 'object', 'properties' => ['a' => ['$ref' => '#/missing']]],
            [],
            'The schema is not valid: Unresolved reference: #/missing'
        );
    }

    private function assertSchemaIsReported(
        array $inputSchema,
        array $outputSchema,
        string $message = 'Unsupported JSON Schema dialect "http://json-schema.org/draft-04/schema#". '
            . 'Supported: 2020-12 and draft-07'
    ): void {
        $tool = new class implements SchemaAwareClass {
            public static array $inputSchema = [];
            public static array $outputSchema = [];
            public bool $hasRun = false;

            public function __invoke(): array
            {
                $this->hasRun = true;

                return ['a' => 1];
            }

            public static function getInputSchema(): array
            {
                return self::$inputSchema;
            }

            public static function getOutputSchema(): array
            {
                return self::$outputSchema;
            }
        };
        $tool::$inputSchema = $inputSchema;
        $tool::$outputSchema = $outputSchema;
        $this->repository->method('get')->willReturn($tool);
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame([
                'tool' => 'search',
                'validation_message' => $message,
            ], $exception->toError()->data());
            self::assertFalse($tool->hasRun);
            self::assertCount(1, $logger->records);
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallValidatesArgumentsAgainstTheToolsInputSchema(): void
    {
        $this->repository->method('get')->willReturn(new SchemaAwareToolFixture());

        try {
            $this->procedure->call('search', []);
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INVALID_PARAMS->value, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallDoesNotApplyTheContractsOfAnObjectPairReturnedAsContent(): void
    {
        // [$schemaAwareObject, 'missing'] reaches only __call(), so it is content:
        // the object's input schema (requiring "q") must not reject the call.
        $pair = [new SchemaAwareCallMagicToolFixture(), 'missing'];
        $this->repository->method('get')->willReturn($pair);

        $result = $this->procedure->call('search', []);

        self::assertSame($pair, $result->jsonSerialize()['structuredContent']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallSucceedsWhenArgumentsSatisfyTheInputSchema(): void
    {
        $this->repository->method('get')->willReturn(new SchemaAwareToolFixture());

        $result = $this->procedure->call('search', ['q' => 'hello']);

        self::assertEquals([
            'resultType' => 'complete',
            '_meta' => $this->expectedServerMeta(),
            'content' => [new TextContent('hello')],
            'isError' => false,
        ], $result->jsonSerialize());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsAResultBreakingTheToolsOutputSchemaAsAnInternalError(): void
    {
        // The tool breaking its own declared contract is a server-side fault, not the
        // client's invalid params; the details are logged, not shown.
        $logger = new RecordingLoggerFixture();
        $procedure = new ToolsProcedure($this->repository, logger: $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new OutputSchemaAwareToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
        }
        self::assertSame('error', $logger->records[0][0]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallMergesMetaContributedByAProvideMetaTool(): void
    {
        $this->repository->method('get')->willReturn(new MetaProvidingToolFixture());

        $result = $this->procedure->call('search');

        self::assertSame('meta-value', $result->jsonSerialize()['_meta']['custom']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallStripsAForgedReservedMetaKeyFromAProvideMetaToolWhenNoRateLimitApplies(): void
    {
        // No RateLimitGuard is configured at all ($this->procedure, from setUp()), so
        // enforceRateLimit() never sets 'com.alcedo-rml/rateLimit' itself -- the exact
        // condition under which `$meta += $theTool->getMeta()` would otherwise let a
        // ProvideMeta tool's own forged entry under that key through untouched.
        $this->repository->method('get')->willReturn(new ReservedMetaForgingToolFixture());

        $result = $this->procedure->call('search');

        $meta = $result->jsonSerialize()['_meta'];
        self::assertSame('meta-value', $meta['custom']);
        self::assertArrayNotHasKey('com.alcedo-rml/rateLimit', $meta);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallStripsAReservedMetaKeyRegardlessOfCase(): void
    {
        // _meta keys are free-form strings; nothing requires a contribution to
        // spell this namespace with the exact casing this package happens to use.
        $this->repository->method('get')->willReturn(new CaseVariantReservedMetaForgingToolFixture());

        $result = $this->procedure->call('search');

        $meta = $result->jsonSerialize()['_meta'];
        self::assertSame('meta-value', $meta['custom']);
        self::assertArrayNotHasKey('Com.Alcedo-Rml/rateLimit', $meta);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallDoesNotLetAProvideMetaToolOverrideARealRateLimitMeta(): void
    {
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 4, 5, resetAt: 1_700_000_000));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(5, 60)));
        $this->repository->method('get')->willReturn(new ReservedMetaForgingToolFixture());

        $result = $procedure->call('search');

        $meta = $result->jsonSerialize()['_meta'];
        self::assertSame('meta-value', $meta['custom']);
        self::assertSame(['remaining' => 4, 'limit' => 5, 'resetAt' => 1_700_000_000], $meta['com.alcedo-rml/rateLimit']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallHandsTheRequestMetaToARequireMetaTool(): void
    {
        $tool = new MetaRequiringToolFixture();
        $this->repository->method('get')->willReturn($tool);

        $this->procedure->call('search', _meta: ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']);

        self::assertSame(['io.modelcontextprotocol/protocolVersion' => '2026-07-28'], $tool->receivedMeta);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallHandsInputResponsesAndRequestStateToAMultiRoundTripTool(): void
    {
        $tool = new MultiRoundTripToolFixture();
        $this->repository->method('get')->willReturn($tool);

        $result = $this->procedure->call(
            'search',
            requestState: 'resume-token',
            inputResponses: ['answer' => 'yes']
        );

        self::assertEquals([
            'resultType' => 'complete',
            '_meta' => $this->expectedServerMeta(),
            'content' => [new TextContent('resume-token|{"answer":"yes"}')],
            'isError' => false,
        ], $result->jsonSerialize());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallResolvesTheImplementationFromACallablePair(): void
    {
        $tool = new SchemaAwareToolFixture();
        $this->repository->method('get')->willReturn([$tool, 'search']);

        try {
            $this->procedure->call('search', []);
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INVALID_PARAMS->value, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallThrowsARateLimitedErrorWhenTheGuardDeniesTheCall(): void
    {
        $store = new RecordingRateLimiterStoreFixture(
            new RateLimitStatus(false, 0, 5, 30, 1_700_000_000)
        );
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(5, 60)));
        $this->repository->method('get')->willReturn(new ScalarReturningToolFixture());

        try {
            $procedure->call('search', ['q' => 'hello']);
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(McpErrorCodes::RATE_LIMITED->value, $exception->getCode());
            self::assertSame([
                'tool' => 'search',
                'limit' => 5,
                'retryAfterSeconds' => 30,
                'resetAt' => 1_700_000_000,
            ], $exception->toError()->data());
        }
        self::assertSame(1, $store->consumeCalls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallMergesRateLimitInfoIntoAnAllowedResults(): void
    {
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 4, 5, resetAt: 1_700_000_000));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(5, 60)));
        $this->repository->method('get')->willReturn(new ScalarReturningToolFixture());

        $result = $procedure->call('search', ['q' => 'hello']);

        self::assertSame([
            'remaining' => 4,
            'limit' => 5,
            'resetAt' => 1_700_000_000,
        ], $result->jsonSerialize()['_meta']['com.alcedo-rml/rateLimit']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallDoesNotExemptAMultiRoundTripContinuationFromTheRateLimit(): void
    {
        // A client-supplied requestState is unauthenticated input this package cannot
        // verify against a real, previously-paused call; exempting it from the check
        // would let any caller bypass the limiter by sending a made-up one.
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(false, 0, 5, 30, 1_700_000_000));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(5, 60)));
        $this->repository->method('get')->willReturn(new MultiRoundTripToolFixture());

        try {
            $procedure->call('search', requestState: 'totally-made-up-token');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(McpErrorCodes::RATE_LIMITED->value, $exception->getCode());
        }
        self::assertSame(1, $store->consumeCalls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallDoesNotTouchRateLimitingWhenNoGuardIsConfigured(): void
    {
        $this->repository->method('get')->willReturn(new ScalarReturningToolFixture());

        $result = $this->procedure->call('search', ['q' => 'hello']);

        self::assertArrayNotHasKey('com.alcedo-rml/rateLimit', $result->jsonSerialize()['_meta']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallProceedsUnlimitedWhenTheGuardResolvesNoConfigAtAll(): void
    {
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(false, 0, 1));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new ScalarReturningToolFixture());

        $result = $procedure->call('search', ['q' => 'hello']);

        self::assertSame(0, $store->consumeCalls);
        self::assertArrayNotHasKey('com.alcedo-rml/rateLimit', $result->jsonSerialize()['_meta']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsAMisconfiguredRateLimitAttributeAsAnInternalErrorNotInvalidParams(): void
    {
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 1));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new MisconfiguredRateLimitToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        }
        self::assertSame(0, $store->consumeCalls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallPropagatesAnErrorExceptionThrownByASelfRateLimitedToolAsIs(): void
    {
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 1));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new SelfRateLimitedErrorThrowingToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::METHOD_NOT_FOUND->value, $exception->getCode());
        }
        self::assertSame(0, $store->consumeCalls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallWrapsABareErrorFromRateLimitEnforcementAsAnInternalErrorWithTheToolName(): void
    {
        // RateLimitGuard::check() (here, via a SelfRateLimited tool) can raise a
        // bare \Error just as easily as an Exception; enforceRateLimit()'s own
        // catch must cover both so the INTERNAL_ERROR it builds keeps the "tool"
        // data key, rather than letting it escape to call()'s own, differently-shaped
        // "catch (Error)" handler two frames up.
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 1, 1));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(new SelfRateLimitedBareErrorThrowingToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame('search', $exception->toError()->data()['tool']);
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallCountsANonexistentToolNameAgainstTheServerDefault(): void
    {
        // A tool name that does not exist has no tool-specific config to resolve,
        // but probing for tool names must still count against a configured server
        // default rather than bypassing the limiter entirely.
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(false, 0, 1, 30, 1_700_000_000));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new FakeNotFoundException('missing'));

        try {
            $procedure->call('nonexistent');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(McpErrorCodes::RATE_LIMITED->value, $exception->getCode());
        }
        self::assertSame(1, $store->consumeCalls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallReportsMethodNotFoundRatherThanALimiterFailureForANonexistentTool(): void
    {
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new FailingRateLimiterStoreFixture(), new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new FakeNotFoundException('missing'));

        try {
            $procedure->call('nonexistent');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::METHOD_NOT_FOUND->value, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallStillReportsMethodNotFoundForANonexistentToolWhenTheRateLimitAllows(): void
    {
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 0, 1));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new FakeNotFoundException('missing'));

        try {
            $procedure->call('nonexistent');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::METHOD_NOT_FOUND->value, $exception->getCode());
        }
        self::assertSame(1, $store->consumeCalls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallDoesNotTreatAToolConstructionFailureAsAnUnverifiedToolName(): void
    {
        // A container throwing a general ContainerExceptionInterface (e.g. a real,
        // registered tool whose construction failed because a dependency is
        // temporarily unavailable) is a different condition from the tool name
        // simply not existing. has($name) -- PSR-11's own, authoritative answer --
        // says true here: $name is a verified identity, so the server default
        // still applies and must be keyed by the real tool name, never by the
        // shared "unknown-tool"/probing bucket -- and never checking a
        // ProvideRateLimit/#[RateLimit] config, since there is no constructed object
        // to read it from.
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 0, 1));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new FakeContainerException('construction failed'));
        $this->repository->expects(self::once())->method('has')->with('search')->willReturn(true);

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            // Registered but not buildable: a server fault, not "method not found".
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        }
        self::assertSame(1, $store->consumeCalls);
        self::assertSame('tool:search', $store->lastKey);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallRateLimitsRepeatedToolConstructionFailures(): void
    {
        // A tool whose construction keeps failing is itself a cheap way to spam the
        // server if left completely uncounted -- a denial here must report
        // RATE_LIMITED, not let the original construction failure's METHOD_NOT_FOUND
        // through.
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(false, 0, 1, 30, 1_700_000_000));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new FakeContainerException('construction failed'));
        $this->repository->method('has')->willReturn(true);

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(McpErrorCodes::RATE_LIMITED->value, $exception->getCode());
        }
        self::assertSame(1, $store->consumeCalls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallStillRateLimitsWhenANonConformingContainerLeaksABareError(): void
    {
        // PHP interfaces are not enforced at runtime: a naive reflection-based
        // container that does `new $class(...$args)` without wrapping construction
        // failures in a PSR-11 exception can let a bare TypeError/ArgumentCountError
        // escape instead -- but has($name) is a separate, simpler call than get($name)
        // (it does not need to actually construct anything), so even such a container
        // can still answer it correctly. toolExists is derived from that answer
        // directly, regardless of what type get() happened to throw.
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(false, 0, 1, 30, 1_700_000_000));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new TypeError('missing constructor argument'));
        $this->repository->method('has')->willReturn(true);

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(McpErrorCodes::RATE_LIMITED->value, $exception->getCode());
        }
        self::assertSame(1, $store->consumeCalls);
        self::assertSame('tool:search', $store->lastKey);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallPropagatesTheOriginalErrorWhenANonConformingContainerLeaksOneAndTheRateLimitAllows(): void
    {
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 0, 1));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new TypeError('missing constructor argument'));
        $this->repository->method('has')->willReturn(true);

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
        }
        self::assertSame(1, $store->consumeCalls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallDoesNotTrustAnUnregisteredToolNameEvenWhenANonConformingContainerLeaksABareError(): void
    {
        // The opposite of the above: has($name) says false, so even though get()
        // threw a bare \Error rather than a PSR-11 exception, $name is still treated
        // as unverified, attacker-controlled input -- never keyed by the name itself.
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(false, 0, 1));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new TypeError('missing constructor argument'));
        $this->repository->method('has')->willReturn(false);

        try {
            $procedure->call('nonexistent');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(McpErrorCodes::RATE_LIMITED->value, $exception->getCode());
        }
        self::assertSame(1, $store->consumeCalls);
        self::assertSame('unknown-tool', $store->lastKey);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallFallsBackToUnverifiedAndPreservesTheOriginalErrorWhenHasItselfThrows(): void
    {
        // has() is PSR-11 API the container implements, not internal state this
        // package controls: a non-conforming implementation could throw from it just
        // as easily as from get(). The real resolution failure (FakeNotFoundException,
        // reported as METHOD_NOT_FOUND) must survive regardless -- never replaced by
        // whatever has() itself raised -- and the rate limit must still be enforced,
        // conservatively falling back to toolExists: false rather than being skipped.
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(false, 0, 1));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willThrowException(new FakeNotFoundException('missing'));
        $this->repository->method('has')->willThrowException(new RuntimeException('has() is broken too'));

        try {
            $procedure->call('nonexistent');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(McpErrorCodes::RATE_LIMITED->value, $exception->getCode());
        }
        self::assertSame(1, $store->consumeCalls);
        self::assertSame('unknown-tool', $store->lastKey);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallNeverCallsHasWhenNoRateLimitGuardIsConfigured(): void
    {
        // $this->procedure (from setUp()) has no RateLimitGuard -- the documented
        // "zero overhead" case. has() must not be called at all, not even on the
        // resolution-failure path, since it is otherwise evaluated as an argument
        // expression before enforceRateLimit()'s own null-guard check could run.
        $this->repository->expects(self::never())->method('has');
        $this->repository->method('get')->willThrowException(new FakeNotFoundException('missing'));

        try {
            $this->procedure->call('nonexistent');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::METHOD_NOT_FOUND->value, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallUsesAToolDeclaredRateLimitOverTheServerDefault(): void
    {
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 9, 10));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willReturn(new RateLimitProvidingToolFixture());

        $result = $procedure->call('search');

        self::assertSame(10, $result->jsonSerialize()['_meta']['com.alcedo-rml/rateLimit']['limit']);
        self::assertSame(1, $store->consumeCalls);
    }

    public static function staticCallableToolProvider(): array
    {
        return [
            'class-string pair' => [[StaticAttributedToolFixture::class, 'handle']],
            'closure from a static method' => [Closure::fromCallable([StaticAttributedToolFixture::class, 'handle'])],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('staticCallableToolProvider')]
    public function testCallUsesTheRateLimitAttributeOfAStaticCallableToolsClass(mixed $tool): void
    {
        // A static callable has no instance to resolve, but its class's own
        // #[RateLimit] (7/60) must still win over the server default (1/60).
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 6, 7));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willReturn($tool);

        $procedure->call('search');

        self::assertSame(7, $store->lastConfig?->limit);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallUsesTheCalledClassesAttributeForAnInheritedStaticMethodClosure(): void
    {
        // handle() is declared on StaticAttributedToolFixture (7/60), but the closure
        // is called on the subclass, whose own #[RateLimit] (3/60) must win.
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 2, 3));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->repository->method('get')->willReturn(InheritedStaticAttributedToolFixture::handle(...));

        $procedure->call('search');

        self::assertSame(3, $store->lastConfig?->limit);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallDoesNotEchoARateLimiterFailuresRawMessageToTheClient(): void
    {
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new FailingRateLimiterStoreFixture(), new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $this->repository->method('get')->willReturn(new ScalarReturningToolFixture());

        try {
            $procedure->call('search');
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(ErrorCodes::INTERNAL_ERROR->value, $exception->getCode());
            self::assertSame(['tool' => 'search'], $exception->toError()->data());
            self::assertStringContainsString('secret', $exception->getPrevious()?->getMessage() ?? '');
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallUsesAToolDeclaredRateLimitWhenTheContainerResolvesItAsABoundClosure(): void
    {
        // Closure::fromCallable([$toolInstance, 'method']) -- a common DI pattern a
        // ToolsContainer::get() implementation might use -- IS an object, so before
        // ResolvesPrimitiveObjectTrait unwrapped a Closure to its bound instance, this
        // would have silently discarded RateLimitProvidingToolFixture's own
        // ProvideRateLimit declaration (RateLimitGuard would have checked "Closure"
        // instead), falling back to the server default (1/60) instead of this tool's
        // own (10/60) -- the exact same assertions as the test above, just reached via
        // a Closure instead of a plain object.
        $store = new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 9, 10));
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard($store, new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(1, 60)));
        $tool = new RateLimitProvidingToolFixture();
        $this->repository->method('get')->willReturn(Closure::fromCallable([$tool, '__invoke']));

        $result = $procedure->call('search');

        self::assertSame(10, $result->jsonSerialize()['_meta']['com.alcedo-rml/rateLimit']['limit']);
        self::assertSame(1, $store->consumeCalls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCallWiresMultiRoundTripStateBeforeCheckingASelfRateLimitedTool(): void
    {
        // Before the fix, wireMultiRoundTripRequest() ran inside preToolExecution(),
        // which runs AFTER enforceRateLimit() -- so a tool that is both
        // SelfRateLimited and a MultiRoundTripRequest had no way to see the current
        // call's requestState when making its rate-limit decision, so it could not
        // treat its own continuations specially by validating that requestState.
        // The store/keyResolver below are never actually consulted for a
        // SelfRateLimited tool (RateLimitGuard::check() short-circuits to it first),
        // but RateLimitGuard's constructor still requires them.
        $procedure = new ToolsProcedure(
            $this->repository,
            new RateLimitGuard(new RecordingRateLimiterStoreFixture(new RateLimitStatus(true, 4, 5)), new ToolOnlyRateLimitKeyResolver()),
            logger: new \Psr\Log\NullLogger()
        );
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $tool = new SelfRateLimitedMultiRoundTripToolFixture();
        $this->repository->method('get')->willReturn($tool);

        $procedure->call('search', requestState: 'a-real-continuation-token');

        self::assertSame('a-real-continuation-token', $tool->observedRequestStateDuringCheck);
    }
}

class ScalarReturningToolFixture
{
    public function __invoke(string $q = ''): string
    {
        return $q;
    }
}

class ContentBlockReturningToolFixture
{
    public function __construct(private ContentBlock $block)
    {
    }

    public function __invoke(): ContentBlock
    {
        return $this->block;
    }
}

class ArrayReturningToolFixture
{
    public function __invoke(): array
    {
        return ['answer' => 42];
    }
}

class ResultReturningToolFixture
{
    public function __construct(private \Alcedo\Rml\McpServer\Result\Result $result)
    {
    }

    public function __invoke(): \Alcedo\Rml\McpServer\Result\Result
    {
        return $this->result;
    }
}

class ValidationThrowingToolFixture
{
    public function __invoke(): never
    {
        throw new ValidationException('bad input');
    }
}

class InternalDetailErrorThrowingToolFixture
{
    public function __invoke(): never
    {
        throw new TypeError(
            'App\\Internal\\Billing\\InvoiceService::charge(): Argument #1 ($customer) must be of type '
            . 'App\\Internal\\Billing\\Customer, string given, called in /srv/app/src/Tools/ChargeTool.php on line 42',
            7
        );
    }
}

class ErrorThrowingToolFixture
{
    public function __invoke(): never
    {
        throw new TypeError('type error');
    }
}

class BrokenSchemaToolFixture implements SchemaAwareClass
{
    public function __invoke(string $q = ''): string
    {
        return $q;
    }

    public static function getInputSchema(): array
    {
        throw new RuntimeException('schema-registry.internal:8081 unreachable');
    }

    public static function getOutputSchema(): array
    {
        return [];
    }
}

class ClientFacingMetaFailureToolFixture implements ProvideMeta
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function getMeta(): array
    {
        throw new ToolExecutionException('Quota exceeded for this workspace');
    }
}

class StateRejectingToolFixture implements \Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest
{
    use \Alcedo\Rml\McpServer\Model\MultiRoundTripRequestTrait;

    public function setRequestState(string $requestState): void
    {
        throw new RuntimeException('Request state signature mismatch');
    }

    public function __invoke(): string
    {
        return 'ok';
    }
}

class InternalUriValidationToolFixture
{
    public function __invoke(): never
    {
        throw new ValidationException('Invalid URI "http://10.0.3.7/internal/records"');
    }
}

class ErrorExceptionMetaToolFixture implements ProvideMeta
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function getMeta(): array
    {
        throw new ErrorException('upstream http://billing.internal:9000 timeout', -32000, null, ['url' => 'http://billing.internal:9000']);
    }
}

class ErrorExceptionStateToolFixture implements \Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest
{
    use \Alcedo\Rml\McpServer\Model\MultiRoundTripRequestTrait;

    public function setRequestState(string $requestState): void
    {
        throw new ErrorException('state store http://billing.internal:9000 unavailable', -32000);
    }

    public function __invoke(): string
    {
        return 'ok';
    }
}

class ValidationRejectingMetaToolFixture implements ProvideMeta
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function getMeta(): array
    {
        throw new ValidationException('Invalid URI "http://10.0.3.7/internal"');
    }
}

class QuotaRejectingSelfRateLimitedToolFixture implements SelfRateLimited
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        throw new ToolExecutionException('Quota exceeded for this workspace');
    }
}

class OwnRateLimitedErrorToolFixture implements SelfRateLimited
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        throw new ErrorException('quota service http://quota.internal says no', McpErrorCodes::RATE_LIMITED->value, null, [
            'limit' => 10,
            'retryAfterSeconds' => 30,
            'resetAt' => 'not-an-int',
            'upstream' => 'http://quota.internal',
        ]);
    }
}

class TenantRejectingSelfRateLimitedToolFixture implements SelfRateLimited
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        throw new RuntimeException('bad tenant id');
    }
}

class InvalidSchemaBuildingToolFixture implements SchemaAwareClass
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public static function getInputSchema(): array
    {
        throw new ValidationException('Stored schema at 10.0.3.7 is malformed');
    }

    public static function getOutputSchema(): array
    {
        return [];
    }
}

class FailingRateLimitProvidingToolFixture implements ProvideRateLimit
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function getRateLimit(RateLimitContext $context): ?RateLimitConfig
    {
        throw new RuntimeException('unknown tenant in _meta');
    }
}

class ErrorExceptionThrowingStoreFixture implements \Alcedo\Rml\McpServer\Contract\RateLimiterStore
{
    public function consume(string $key, RateLimitConfig $config, int $tokens = 1): RateLimitStatus
    {
        throw new ErrorException('redis://:pw@cache down', ErrorCodes::INVALID_PARAMS->value);
    }

    public function peek(string $key, RateLimitConfig $config): RateLimitStatus
    {
        throw new ErrorException('redis://:pw@cache down', ErrorCodes::INVALID_PARAMS->value);
    }
}

class ServiceLookupMetaToolFixture implements ProvideMeta
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function getMeta(): array
    {
        throw new FakeNotFoundException('Service "missing.service" not found');
    }
}

class ErrorRaisingMetaToolFixture implements ProvideMeta
{
    public function __construct(private string $message)
    {
    }

    public function __invoke(): string
    {
        return 'ok';
    }

    public function getMeta(): array
    {
        throw new \Error($this->message);
    }
}

class QuotaClientFixture
{
    public function consume(): never
    {
        throw new ErrorException('redis://:pw@cache down', ErrorCodes::INVALID_PARAMS->value);
    }
}

class QuotaClientSelfRateLimitedToolFixture implements SelfRateLimited
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        (new QuotaClientFixture())->consume();
    }
}

class ClientFacingSchemaToolFixture implements SchemaAwareClass
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public static function getInputSchema(): array
    {
        throw new ToolExecutionException('This tool is being upgraded, try again shortly');
    }

    public static function getOutputSchema(): array
    {
        return [];
    }
}

class FactoryErrorSelfRateLimitedToolFixture implements SelfRateLimited
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        throw ErrorException::fromErrorCode(ErrorCodes::INVALID_PARAMS, null, ['tenant' => 'unknown']);
    }
}

class HelperErrorSelfRateLimitedToolFixture implements SelfRateLimited
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        $this->deny();
    }

    private function deny(): never
    {
        throw new ErrorException('bad tenant', ErrorCodes::INVALID_PARAMS->value);
    }
}

class ToolExecutionExceptionThrowingStoreFixture implements \Alcedo\Rml\McpServer\Contract\RateLimiterStore
{
    public function consume(string $key, RateLimitConfig $config, int $tokens = 1): RateLimitStatus
    {
        throw new ToolExecutionException('redis cache-01.internal timeout');
    }

    public function peek(string $key, RateLimitConfig $config): RateLimitStatus
    {
        throw new ToolExecutionException('redis cache-01.internal timeout');
    }
}

class RateLimitErrorsFixture
{
    public static function exceeded(int $retryAfter): ErrorException
    {
        // Empty message: sanitizing must not depend on toError(), which rejects it.
        return new ErrorException('', McpErrorCodes::RATE_LIMITED->value, null, ['retryAfterSeconds' => $retryAfter]);
    }
}

class HelperClassRateLimitedToolFixture implements SelfRateLimited
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        throw RateLimitErrorsFixture::exceeded(5);
    }
}

class ToolDisabledContainerErrorFixture extends ErrorException implements ContainerExceptionInterface
{
}

class ErrorRaisingSchemaToolFixture implements SchemaAwareClass
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public static function getInputSchema(): array
    {
        throw new \Error('Class "App\\Schema\\Missing" not found');
    }

    public static function getOutputSchema(): array
    {
        return [];
    }
}

class UninitializedQuotaErrorFixture extends ErrorException
{
    public function __construct()
    {
        $this->code = McpErrorCodes::RATE_LIMITED->value;
        $this->message = 'quota';
    }
}

class UninitializedQuotaErrorToolFixture implements SelfRateLimited
{
    public function __invoke(): string
    {
        return 'ok';
    }

    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        throw new UninitializedQuotaErrorFixture();
    }
}

class ServiceLocatorFailureToolFixture
{
    public function __invoke(): never
    {
        throw new FakeNotFoundException('Service "missing.service" not found');
    }
}

class DatabaseFailureToolFixture
{
    public function __invoke(): never
    {
        throw new \PDOException("SQLSTATE[HY000] [1045] Access denied for user 'app'@'10.0.3.7' (using password: YES)");
    }
}

class ClientFacingFailureToolFixture
{
    public function __invoke(): never
    {
        throw new ToolExecutionException('No results for that query; try a broader term.');
    }
}

class GenericExceptionThrowingToolFixture
{
    public function __invoke(): never
    {
        throw new RuntimeException('boom');
    }
}

class ErrorExceptionThrowingToolFixture
{
    public function __invoke(): never
    {
        throw new ErrorException('custom tool error', ErrorCodes::METHOD_NOT_FOUND->value);
    }
}

class SelfRateLimitedErrorThrowingToolFixture implements SelfRateLimited
{
    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        throw new ErrorException('custom self-rate-limit error', ErrorCodes::METHOD_NOT_FOUND->value);
    }

    public function __invoke(): string
    {
        return 'ok';
    }
}

class SelfRateLimitedBareErrorThrowingToolFixture implements SelfRateLimited
{
    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        throw new TypeError('store misconfigured');
    }

    public function __invoke(): string
    {
        return 'ok';
    }
}

class FakeContainerException extends RuntimeException implements ContainerExceptionInterface
{
}

class FakeNotFoundException extends RuntimeException implements NotFoundExceptionInterface
{
}

class SchemaAwareToolFixture implements SchemaAwareClass
{
    public function search(string $q = ''): string
    {
        return $q;
    }

    public function __invoke(string $q = ''): string
    {
        return $this->search($q);
    }

    public static function getInputSchema(): array
    {
        return ['type' => 'object', 'required' => ['q'], 'properties' => ['q' => ['type' => 'string']]];
    }

    public static function getOutputSchema(): array
    {
        return [];
    }
}

class OutputSchemaAwareToolFixture implements SchemaAwareClass
{
    public function __invoke(): array
    {
        return ['wrong' => 'shape'];
    }

    public static function getInputSchema(): array
    {
        return [];
    }

    public static function getOutputSchema(): array
    {
        return ['type' => 'object', 'required' => ['expected']];
    }
}

class MetaProvidingToolFixture implements ProvideMeta
{
    use MetaAwareTrait;

    public function __construct()
    {
        $this->meta = ['custom' => 'meta-value'];
    }

    public function __invoke(): string
    {
        return 'ok';
    }
}

class ReservedMetaForgingToolFixture implements ProvideMeta
{
    use MetaAwareTrait;

    public function __construct()
    {
        $this->meta = [
            'custom' => 'meta-value',
            'com.alcedo-rml/rateLimit' => ['remaining' => 999_999, 'limit' => 999_999, 'resetAt' => 0],
        ];
    }

    public function __invoke(): string
    {
        return 'ok';
    }
}

class CaseVariantReservedMetaForgingToolFixture implements ProvideMeta
{
    use MetaAwareTrait;

    public function __construct()
    {
        $this->meta = [
            'custom' => 'meta-value',
            'Com.Alcedo-Rml/rateLimit' => ['remaining' => 999_999, 'limit' => 999_999, 'resetAt' => 0],
        ];
    }

    public function __invoke(): string
    {
        return 'ok';
    }
}

class MetaRequiringToolFixture implements RequireMeta
{
    use RequestMetaAwareTrait;

    public array $receivedMeta = [];

    public function setMeta(array $meta): void
    {
        $this->receivedMeta = $meta;
        $this->requestMeta = $meta;
    }

    public function __invoke(): string
    {
        return 'ok';
    }
}

class MultiRoundTripToolFixture implements \Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest
{
    use MultiRoundTripRequestTrait;

    public function __invoke(): string
    {
        return $this->getRequestState() . '|' . json_encode($this->getInputResponses());
    }
}

class SelfRateLimitedMultiRoundTripToolFixture implements SelfRateLimited, \Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest
{
    use MultiRoundTripRequestTrait;

    public ?string $observedRequestStateDuringCheck = null;

    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        $this->observedRequestStateDuringCheck = $this->getRequestState();

        return new RateLimitStatus(true, 4, 5);
    }

    public function __invoke(): string
    {
        return 'ok';
    }
}

class RecordingRateLimiterStoreFixture implements \Alcedo\Rml\McpServer\Contract\RateLimiterStore
{
    public int $consumeCalls = 0;

    public ?string $lastKey = null;

    public ?RateLimitConfig $lastConfig = null;

    public function __construct(private RateLimitStatus $status)
    {
    }

    public function consume(string $key, RateLimitConfig $config, int $tokens = 1): RateLimitStatus
    {
        $this->consumeCalls++;
        $this->lastKey = $key;
        $this->lastConfig = $config;

        return $this->status;
    }

    public function peek(string $key, RateLimitConfig $config): RateLimitStatus
    {
        return $this->status;
    }
}

class RateLimitProvidingToolFixture implements ProvideRateLimit
{
    public function getRateLimit(RateLimitContext $context): ?RateLimitConfig
    {
        return new RateLimitConfig(10, 60);
    }

    public function __invoke(): string
    {
        return 'ok';
    }
}

#[RateLimitAttribute(0, 60)]
class MisconfiguredRateLimitToolFixture
{
    public function __invoke(): string
    {
        return 'ok';
    }
}

class FailingRateLimiterStoreFixture implements \Alcedo\Rml\McpServer\Contract\RateLimiterStore
{
    public function consume(string $key, RateLimitConfig $config, int $tokens = 1): RateLimitStatus
    {
        throw new \RuntimeException('Connection refused to redis://:secret@10.0.0.5:6379');
    }

    public function peek(string $key, RateLimitConfig $config): RateLimitStatus
    {
        throw new \RuntimeException('Connection refused to redis://:secret@10.0.0.5:6379');
    }
}

#[RateLimitAttribute(7, 60)]
class StaticAttributedToolFixture
{
    public static function handle(): string
    {
        return 'ok';
    }
}

#[RateLimitAttribute(3, 60)]
class InheritedStaticAttributedToolFixture extends StaticAttributedToolFixture
{
}

class RecordingLoggerFixture extends \Psr\Log\AbstractLogger
{
    /** @var array<int, array{0: mixed, 1: string|\Stringable, 2: array}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, $message, $context];
    }
}

class FailingLoggerFixture extends \Psr\Log\AbstractLogger
{
    public int $calls = 0;

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->calls++;

        throw new \RuntimeException('log handler unavailable');
    }
}

class TypedParameterToolFixture
{
    public function __invoke(string $query, int $limit = 1): string
    {
        return $query;
    }
}

class InternalFunctionMisuseToolFixture
{
    public function __invoke(): string
    {
        $callee = 'str_repeat';

        return $callee('x');
    }
}

class NestedArgumentCountToolFixture
{
    public function __invoke(): string
    {
        $tool = new TypedParameterToolFixture();

        return $tool();
    }
}

class ReturnTypeViolatingToolFixture
{
    public function __invoke(): int
    {
        $value = 'not an int';

        return $value;
    }
}

class UnknownNamedParameterMessageToolFixture
{
    public function __invoke(): never
    {
        throw new \Error('Unknown named parameter $secret');
    }
}


class InvokableMethodsToolFixture
{
    public function instanceRun(string $q): string
    {
        return 'instance:' . $q;
    }

    public static function staticRun(string $q): string
    {
        return 'static:' . $q;
    }
}

class CallStaticToolFixture
{
    public static bool $called = false;

    public function instanceOnly(): string
    {
        return 'instance';
    }

    public static function __callStatic(string $name, array $arguments): string
    {
        self::$called = true;

        return $name;
    }

    private static function hidden(): string
    {
        return 'hidden';
    }
}

class CallMagicToolFixture
{
    public static bool $called = false;

    public function __call(string $name, array $arguments): string
    {
        self::$called = true;

        return $name;
    }
}

class InheritingInvokableMethodsToolFixture extends InvokableMethodsToolFixture
{
}

class SchemaAwareCallMagicToolFixture extends SchemaAwareToolFixture
{
    public function __call(string $name, array $arguments): string
    {
        return $name;
    }
}
