<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Contract\ProvideMeta;
use Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest;
use Alcedo\Rml\McpServer\Contract\RequireMeta;
use Alcedo\Rml\McpServer\Contract\RequireProgress;
use Alcedo\Rml\McpServer\Contract\SchemaAwareClass;
use Alcedo\Rml\McpServer\Contract\Transport;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Alcedo\Rml\McpServer\Exception\ToolExecutionException;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\MultiRoundTripRequestTrait;
use Alcedo\Rml\McpServer\Model\ProgressAwareTrait;
use Alcedo\Rml\McpServer\Model\RequestMetaAwareTrait;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Progress\Progress;
use Alcedo\Rml\McpServer\Progress\ToolRun;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Tests\Fixtures\ProgressTool;
use Alcedo\Rml\McpServer\Tests\Fixtures\RecordingLogger;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use Nyholm\Psr7\Request as HttpRequest;
use Nyholm\Psr7\Response as HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Follows calls of tools that report progress message by message, as a client sees them.
 */
class ProgressTest extends TestCase
{
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    public function testHttpSendsEachReportWhileTheToolRunsAndThenTheResult(): void
    {
        $steps = [];
        $response = $this->http(function (Progress $progress) use (&$steps): string {
            $steps[] = 'first';
            $progress->report(0, 2, 'Starting');
            $steps[] = 'second';
            $progress->report(1.5);
            $steps[] = 'end';

            return 'done';
        });
        $body = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('no', $response->getHeaderLine('X-Accel-Buffering'));
        self::assertSame([[
            'jsonrpc' => '2.0',
            'method' => 'notifications/progress',
            'params' => ['progressToken' => 'abc', 'progress' => 0, 'total' => 2, 'message' => 'Starting'],
        ]], $this->events($body->read(8192)));
        self::assertSame(['first'], $steps);
        self::assertSame(
            ['progressToken' => 'abc', 'progress' => 1.5],
            $this->events($body->read(8192))[0]['params']
        );
        self::assertSame(['first', 'second'], $steps);
        self::assertFalse($body->eof());

        $last = $this->events($body->read(8192));
        self::assertCount(1, $last);
        self::assertSame(1, $last[0]['id']);
        self::assertSame('done', $last[0]['result']['content'][0]['text']);
        self::assertSame('test', $last[0]['result']['_meta']['io.modelcontextprotocol/serverInfo']['name']);
        self::assertTrue($body->eof());
        self::assertSame('', $body->read(8192));
    }

    public function testStdioWritesTheReportsBeforeTheResult(): void
    {
        $output = fopen('php://memory', 'w+');
        $written = [];
        $response = $this->stdio(function (Progress $progress) use ($output, &$written): string {
            $progress->report(1);
            $written[] = substr_count(stream_get_contents($output, offset: 0), "\n");
            $progress->report(2);

            return 'done';
        }, $output);

        $lines = array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", trim(stream_get_contents($output, offset: 0)))
        );
        self::assertSame([1], $written);
        self::assertSame([1, 2, null], array_map(static fn (array $line): mixed => $line['params']['progress'] ?? null, $lines));
        self::assertSame('done', $lines[2]['result']['content'][0]['text']);
        self::assertSame('done', $response->result()->jsonSerialize()['content'][0]->jsonSerialize()['text']);
    }

    /**
     * @return array<string, array{array, string}> The `_meta` entries, and the Accept header.
     */
    public static function withoutProgress(): array
    {
        $both = 'application/json, text/event-stream';

        return [
            'no token' => [[], $both],
            'null' => [['progressToken' => null], $both],
            'fraction' => [['progressToken' => 1.5], $both],
            'huge number' => [['progressToken' => 1e300], $both],
            'list' => [['progressToken' => ['a']], $both],
            'client without event streams' => [['progressToken' => 'a'], 'application/json'],
            'event streams refused' => [['progressToken' => 'a'], 'application/json, text/event-stream;q=0'],
            'refused with spaces' => [['progressToken' => 'a'], 'application/json, text/event-stream ; Q = 0.000'],
            'text refused' => [['progressToken' => 'a'], 'application/json, text/*;q=0'],
            'malformed weight' => [['progressToken' => 'a'], 'application/json, text/event-stream;q=x'],
            'other text type' => [['progressToken' => 'a'], 'application/json, text/plain'],
            'only a more general range' => [['progressToken' => 'a'], 'application/json, text/event-stream;q=0, */*'],
        ];
    }

    #[TestWith(['application/json, text/event-stream'])]
    #[TestWith(['application/json, TEXT/Event-Stream;q=0.5'])]
    #[TestWith(['application/json, text/*'])]
    #[TestWith(['application/json, */*'])]
    #[TestWith(['application/json;q=0.9, text/*;q=0, text/event-stream'])]
    #[TestWith(['application/json, text/event-stream;charset=utf-8;q=1'])]
    public function testAClientThatAcceptsEventStreamsGetsProgress(string $accept): void
    {
        $response = $this->http(fn (Progress $progress): string => [$progress->report(1), 'done'][1], accept: $accept);

        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
    }

    #[DataProvider('withoutProgress')]
    public function testNothingIsSentIfTheClientCannotUseIt(array $meta, string $accept): void
    {
        $inFiber = null;
        $response = $this->http(function (Progress $progress) use (&$inFiber): string {
            $progress->report(1);
            $inFiber = \Fiber::getCurrent() !== null;

            return 'done';
        }, $meta, $accept);

        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('done', json_decode((string) $response->getBody(), true)['result']['content'][0]['text']);
        self::assertFalse($inFiber);
    }

    #[TestWith([7, 7])]
    #[TestWith([7.0, 7])]
    #[TestWith(['', ''])]
    #[TestWith(['7', '7'])]
    public function testTheTokenIsRepeated(mixed $token, mixed $expected): void
    {
        $body = $this->http(fn (Progress $progress) => $progress->report(1), ['progressToken' => $token])->getBody();

        self::assertSame($expected, $this->events($body->read(8192))[0]['params']['progressToken']);
    }

    public function testACallWithoutAReportIsAnsweredAsUsual(): void
    {
        $response = $this->http(fn (): string => 'done');

        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('done', json_decode((string) $response->getBody(), true)['result']['content'][0]['text']);
    }

    public function testAnErrorBeforeTheFirstReportIsAnsweredAsUsual(): void
    {
        $response = $this->http(fn () => 'done', arguments: ['unknown' => 1]);
        $error = json_decode((string) $response->getBody(), true)['error'];

        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(-32602, $error['code']);
        self::assertSame("The arguments do not match the tool's parameters", $error['data']['validation_message']);
    }

    public function testOnlyReportsThatIncreaseAreSent(): void
    {
        $body = $this->http(function (Progress $progress): string {
            foreach ([-1, -1, -2, NAN, INF, 0, 0.5, 0.5, 3] as $value) {
                $progress->report($value, INF);
            }

            return 'done';
        })->getBody();

        $events = $this->events($body->getContents());
        array_pop($events);

        self::assertSame([-1, 0, 0.5, 3], array_column(array_column($events, 'params'), 'progress'));
        self::assertArrayNotHasKey('total', $events[0]['params']);
    }

    public function testNothingIsSentAfterTheResult(): void
    {
        $kept = null;
        $body = $this->http(function (Progress $progress) use (&$kept): string {
            $kept = $progress;
            $progress->report(1);

            return 'done';
        })->getBody();
        $events = $this->events($body->getContents());

        $kept->report(2);

        self::assertArrayHasKey('result', end($events));
        self::assertTrue($body->eof());
        self::assertSame('', $body->read(8192));
    }

    public function testAReportThatCannotBeEncodedIsLeftOut(): void
    {
        $body = $this->http(function (Progress $progress): string {
            $progress->report(1, message: "\xFF");
            $progress->report(2);

            return 'done';
        })->getBody();

        $events = $this->events($body->getContents());

        self::assertCount(2, $events);
        self::assertSame(2, $events[0]['params']['progress']);
    }

    /**
     * @return array<string, array{\Throwable, string|int}> What the tool throws, and the text of the
     *                                                      result or the code of the error.
     */
    public static function failures(): array
    {
        return [
            'for the client' => [new ToolExecutionException('No such city'), 'No such city'],
            'internal' => [new \RuntimeException('secret'), ToolsProcedure::GENERIC_TOOL_ERROR_MESSAGE],
            'fault' => [new \Error('secret'), -32603],
        ];
    }

    #[DataProvider('failures')]
    public function testAFailureAfterAReportIsClassifiedAsUsual(\Throwable $failure, string|int $expected): void
    {
        $body = $this->http(function (Progress $progress) use ($failure): never {
            $progress->report(1);

            throw $failure;
        })->getBody();

        $contents = $body->getContents();
        $last = $this->events($contents)[1];

        self::assertSame(1, $last['id']);
        self::assertSame($expected, $last['error']['code'] ?? $last['result']['content'][0]['text']);
        self::assertStringNotContainsString('secret', $contents);
        if ($expected !== 'No such city') {
            self::assertSame($failure, $this->logger->records[0][2]['exception']);
        }
    }

    public function testDevModeAppliesToALateError(): void
    {
        $body = $this->http(function (Progress $progress): never {
            $progress->report(1);

            throw new \Error('secret');
        }, devMode: true)->getBody();

        self::assertSame(-32603, $this->events($body->getContents())[1]['error']['code']);
    }

    public function testTheResultIsCheckedAndGetsItsMetaAfterTheReports(): void
    {
        $tool = new class (fn (Progress $progress, int $number): array => [$progress->report(1), ['sum' => $number]][1])
            extends ProgressTool implements SchemaAwareClass, ProvideMeta {
            public static function getInputSchema(): array
            {
                return ['type' => 'object'];
            }

            public static function getOutputSchema(): array
            {
                return ['type' => 'object', 'properties' => ['sum' => ['type' => 'integer', 'maximum' => 5]]];
            }

            public function getMeta(): array
            {
                return ['com.example/a' => 'b'];
            }
        };

        $valid = $this->events($this->http($tool, arguments: ['number' => 5])->getBody()->getContents())[1];
        $invalid = $this->events($this->http($tool, arguments: ['number' => 6])->getBody()->getContents())[1];

        self::assertSame(['sum' => 5], $valid['result']['structuredContent']);
        self::assertSame('b', $valid['result']['_meta']['com.example/a']);
        self::assertSame(-32603, $invalid['error']['code']);
    }

    /**
     * As in a server that sends several responses at the same time.
     */
    #[TestWith(['object'])]
    #[TestWith(['pair'])]
    #[TestWith(['closure'])]
    public function testCallsOfASharedToolDoNotMix(string $shape): void
    {
        $tool = new class () implements RequireMeta, RequireProgress {
            use ProgressAwareTrait;
            use RequestMetaAwareTrait;

            public function __invoke(): string
            {
                foreach ([1, 2] as $step) {
                    $this->reportProgress($step, message: $this->getRequestMeta()['com.example/client']);
                }

                return $this->getRequestMeta()['com.example/client'];
            }
        };
        $server = $this->server(match ($shape) {
            'object' => $tool,
            'pair' => [$tool, '__invoke'],
            'closure' => $tool->__invoke(...),
        });
        $bodies = [];
        foreach (['alice', 'bob'] as $client) {
            $bodies[$client] = $this->handleHttp(
                $server,
                ['progressToken' => $client, 'com.example/client' => $client]
            )[1]->getBody();
        }

        $events = ['alice' => [], 'bob' => []];
        while (!$bodies['alice']->eof() || !$bodies['bob']->eof()) {
            foreach ($bodies as $client => $body) {
                array_push($events[$client], ...$this->events($body->read(8192)));
            }
        }

        foreach ($events as $client => $messages) {
            self::assertCount(3, $messages);
            self::assertSame([$client, $client], array_column(array_column($messages, 'params'), 'progressToken'));
            self::assertSame([$client, $client], array_column(array_column($messages, 'params'), 'message'));
            self::assertSame($client, $messages[2]['result']['content'][0]['text']);
        }
    }

    /**
     * The object has no __invoke(): if the method got lost, its properties would be the result.
     */
    #[DataProvider('methodTools')]
    public function testAMethodOfAToolReportsProgress(mixed $tool): void
    {
        $events = $this->events((string) $this->handleHttp($this->server($tool))[1]->getBody());
        self::assertCount(2, $events);
        self::assertSame(1, $events[0]['params']['progress']);
        self::assertSame('ran', $events[1]['result']['content'][0]['text']);

        $withoutToken = (string) $this->handleHttp($this->server($tool), [])[1]->getBody();
        self::assertSame('ran', json_decode($withoutToken, true)['result']['content'][0]['text']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function methodTools(): array
    {
        $tool = new class () implements RequireProgress {
            use ProgressAwareTrait;

            public string $dsn = 'secret';

            public function run(): string
            {
                $this->reportProgress(1);

                return 'ran';
            }

            private function hidden(): string
            {
                return $this->run();
            }

            public function hiddenTool(): \Closure
            {
                return $this->hidden(...);
            }

            public function __call(string $name, array $arguments): string
            {
                return $this->run();
            }
        };

        return [
            'pair' => [[$tool, 'run']],
            'first-class callable' => [$tool->run(...)],
            'Closure::fromCallable()' => [\Closure::fromCallable([$tool, 'run'])],
            'private method' => [$tool->hiddenTool()],
            '__call()' => [$tool->magic(...)],
        ];
    }

    /**
     * The way docs/tools.md describes for a tool that keeps references to itself.
     */
    public function testAToolCanRenewItsReferencesToItself(): void
    {
        $tool = new class () implements RequireProgress {
            use ProgressAwareTrait;

            private array $handlers;

            public function __construct()
            {
                $this->handlers = ['import' => $this->import(...)];
            }

            public function __clone()
            {
                $this->handlers = ['import' => $this->import(...)];
            }

            public function __invoke(): string
            {
                return $this->handlers['import']();
            }

            private function import(): string
            {
                $this->reportProgress(1);

                return 'imported';
            }
        };

        $events = $this->events((string) $this->handleHttp($this->server($tool))[1]->getBody());

        self::assertCount(2, $events);
        self::assertSame(1, $events[0]['params']['progress']);
        self::assertSame('imported', $events[1]['result']['content'][0]['text']);
    }

    #[TestWith([[]])]
    #[TestWith([['progressToken' => 'abc']])]
    public function testAToolGetsItsStateOnce(array $meta): void
    {
        $tool = new class () implements MultiRoundTripRequest, RequireMeta, RequireProgress {
            use ProgressAwareTrait;

            public array $set = [];

            public function setMeta(array $meta): void
            {
                $this->set[] = 'meta';
            }

            public function setInputResponses(array $inputResponses): void
            {
                $this->set[] = 'responses';
            }

            public function setRequestState(string $requestState): void
            {
                $this->set[] = 'state';
            }

            public function __invoke(): string
            {
                return implode(' ', $this->set);
            }
        };

        $body = (string) $this->handleHttp($this->server($tool), $meta)[1]->getBody();

        self::assertSame('responses state meta', json_decode($body, true)['result']['content'][0]['text']);
    }

    /**
     * The container waits in list(), after the tool object has got the state of the call.
     */
    public function testAToolKeepsTheStateOfItsCallWhenAnotherOneEndsMeanwhile(): void
    {
        $tool = new class () implements MultiRoundTripRequest, RequireMeta, RequireProgress {
            use MultiRoundTripRequestTrait;
            use ProgressAwareTrait;
            use RequestMetaAwareTrait;

            public function __invoke(): string
            {
                return $this->getRequestMeta()['com.example/client'];
            }
        };
        $server = $this->server($tool, beforeList: static function (): void {
            if (\Fiber::getCurrent() !== null) {
                \Fiber::suspend();
            }
        });
        $other = clone $server; // With the same McpProtocol.
        $call = fn (McpServer $server, string $client): string => json_decode(
            (string) $this->handleHttp($server, ['com.example/client' => $client])[1]->getBody(),
            true
        )['result']['content'][0]['text'];

        $first = new \Fiber(fn (): string => $call($server, 'alice'));
        $first->start();
        self::assertSame('bob', $call($other, 'bob'));
        while (!$first->isTerminated()) {
            $first->resume();
        }

        self::assertSame('alice', $first->getReturn());
    }

    public function testACallReportsWhenAnotherOneEndsMeanwhile(): void
    {
        $server = $this->server(
            new ProgressTool(fn (Progress $progress): string => [$progress->report(1), 'done'][1]),
            static function (): void {
                if (\Fiber::getCurrent() !== null) {
                    \Fiber::suspend();
                }
            }
        );

        $other = clone $server; // With the same McpProtocol.

        $first = new \Fiber(fn (): string => (string) $this->handleHttp($server)[1]->getBody());
        $first->start();
        self::assertCount(2, $this->events((string) $this->handleHttp($other)[1]->getBody()));
        $first->resume();

        self::assertCount(2, $this->events($first->getReturn()));
    }

    public function testAToolThatCannotBeClonedRunsWithoutProgress(): void
    {
        $tool = new class (fn (Progress $progress): string => [$progress->report(1), 'done'][1]) extends ProgressTool {
            private function __clone()
            {
            }
        };

        $response = $this->http($tool);

        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('done', json_decode((string) $response->getBody(), true)['result']['content'][0]['text']);
    }

    public function testAToolThatRefusesToBeClonedRunsWithoutProgress(): void
    {
        $tool = new class (fn (Progress $progress): string => [$progress->report(1), 'done'][1]) extends ProgressTool {
            public function __clone()
            {
                throw new \LogicException('One instance only');
            }
        };

        $response = $this->http($tool);

        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('done', json_decode((string) $response->getBody(), true)['result']['content'][0]['text']);
    }

    public function testClosingTheStreamStopsTheTool(): void
    {
        $steps = [];
        $body = $this->http(function (Progress $progress) use (&$steps): string {
            try {
                $progress->report(1);
                $steps[] = 'went on';
            } catch (\Throwable) {
                $steps[] = 'caught';
            } finally {
                $steps[] = 'cleaned up';
                $progress->report(2);
            }

            return 'done';
        })->getBody();
        $body->read(8192);

        $body->close();

        self::assertSame(['cleaned up'], $steps);
        self::assertTrue($body->eof());
        self::assertSame('', $body->read(8192));
    }

    /**
     * @return array<string, array{string, string}> A script, and its output.
     */
    public static function abandonedRuns(): array
    {
        return [
            'the response is dropped' => ['dropped-response.php', 'paused, cleaned up, end'],
            'the process ends' => ['abandoned-tool-run.php', 'end, cleaned up'],
        ];
    }

    #[DataProvider('abandonedRuns')]
    public function testAnAbandonedToolCleansUp(string $script, string $expected): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/' . $script],
            [1 => ['pipe', 'w']],
            $pipes,
            env_vars: ['XDEBUG_MODE' => 'off'] + getenv()
        );
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame($expected, $output);
        self::assertSame(0, proc_close($process));
    }

    public function testAFailureWhileTheToolIsStoppedIsIgnored(): void
    {
        $body = $this->http(function (Progress $progress): string {
            try {
                $progress->report(1);
            } finally {
                throw new \RuntimeException('cleanup failed');
            }
        })->getBody();

        $body->close();

        self::assertTrue($body->eof());
    }

    public function testStdioStopsTheToolIfTheOutputFails(): void
    {
        $steps = [];
        // Opened for reading, so that writing fails.
        $output = fopen('php://memory', 'r');
        try {
            @$this->stdio(function (Progress $progress) use (&$steps): string {
                try {
                    $progress->report(1);
                    $steps[] = 'went on';
                } finally {
                    $steps[] = 'cleaned up';
                }

                return 'done';
            }, $output);
            self::fail('The failure was not reported.');
        } catch (OutputWriteFailedException) {
            self::assertSame(['cleaned up'], $steps);
        }
    }

    public function testReportsFromAFiberOfTheToolAreSentWithTheNextMessage(): void
    {
        $body = $this->http(function (Progress $progress): string {
            $part = new \Fiber(function () use ($progress): void {
                $progress->report(1);
                \Fiber::suspend();
                $progress->report(2);
            });
            $part->start();
            $part->resume();

            return 'done';
        })->getBody();

        $events = $this->events($body->getContents());

        self::assertSame([1, 2], array_column(array_column($events, 'params'), 'progress'));
        self::assertSame('done', $events[2]['result']['content'][0]['text']);
    }

    public function testSuspendingTheFiberOfTheToolFailsTheCall(): void
    {
        $body = $this->http(function (Progress $progress): string {
            $progress->report(1);
            \Fiber::suspend('waiting');

            return 'done';
        })->getBody();

        $last = $this->events($body->getContents())[1];

        self::assertTrue($last['result']['isError']);
        self::assertStringContainsString('cannot suspend', $this->logger->records[0][2]['exception']->getMessage());
    }

    /**
     * As code that retries whatever fails, such as an event loop.
     */
    public function testAToolThatSuspendsAgainIsStopped(): void
    {
        $steps = [];
        $body = $this->http(function (Progress $progress) use (&$steps): string {
            $progress->report(1);
            try {
                while (true) {
                    try {
                        \Fiber::suspend('waiting');
                        break;
                    } catch (\Throwable) {
                        $steps[] = 'caught';
                    }
                }
            } finally {
                $steps[] = 'cleaned up';
            }

            return 'done';
        })->getBody();

        $last = $this->events($body->getContents())[1];

        self::assertTrue($last['result']['isError']);
        self::assertSame(['caught', 'cleaned up'], $steps);
        self::assertStringContainsString('again', $this->logger->records[0][2]['exception']->getMessage());
    }

    public function testANotificationGetsNoReports(): void
    {
        $output = fopen('php://memory', 'w+');
        $ran = false;
        $this->stdio(function (Progress $progress) use (&$ran): void {
            $progress->report(1);
            $ran = true;
        }, $output, null);

        self::assertTrue($ran);
        self::assertSame('', stream_get_contents($output, offset: 0));
    }

    public function testATransportThatOnlyAnswersDropsTheReports(): void
    {
        $transport = new class ($this->message(['progressToken' => 'abc'], [], 1)) implements Transport {
            public array $written = [];

            public function __construct(private readonly array $message)
            {
            }

            public function validatePreExecution(Request|BatchRequest $request): void
            {
            }

            public function validateInput(): void
            {
            }

            public function read(): Request
            {
                return new RequestFactory()->fromArray($this->message);
            }

            public function validatePostExecution(Response|BatchResponse $response): void
            {
            }

            public function write(Response|BatchResponse $response): int
            {
                $this->written[] = $response;

                return 1;
            }
        };

        $this->server(new ProgressTool(function (Progress $progress): string {
            $progress->report(1);

            return 'done';
        }))->withTransport($transport)->handle(new Server('test', '1.0.0'));

        self::assertCount(1, $transport->written);
        self::assertTrue($transport->written[0]->isSuccess());
    }

    public function testTheProcedureItselfReturnsTheRun(): void
    {
        $tool = new ProgressTool(fn (): string => 'done');
        $tool->setProgress(new Progress());

        // Used without a server, as in the unit test of a tool.
        self::assertSame('done', $tool());
        self::assertInstanceOf(ToolRun::class, $this->handleHttp(fn (Progress $progress) => $progress->report(1))[0]->result());
    }

    private function http(
        \Closure|ProgressTool $tool,
        array $meta = ['progressToken' => 'abc'],
        string $accept = 'application/json, text/event-stream',
        array $arguments = [],
        bool $devMode = false
    ): ResponseInterface {
        return $this->handleHttp($tool, $meta, $accept, $arguments, $devMode)[1];
    }

    /**
     * @return array{Response, ResponseInterface}
     */
    private function handleHttp(
        \Closure|ProgressTool|McpServer $tool,
        array $meta = ['progressToken' => 'abc'],
        string $accept = 'application/json, text/event-stream',
        array $arguments = [],
        bool $devMode = false
    ): array {
        $transport = new HttpTransport(new HttpRequest('POST', 'http://localhost/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => $accept,
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => 'tool',
        ], json_encode($this->message($meta, $arguments, 1), JSON_PRESERVE_ZERO_FRACTION)), new HttpResponse(
            headers: ['Content-Type' => 'application/json']
        ));
        $server = ($tool instanceof McpServer ? $tool : $this->server($this->progressTool($tool)))->withTransport($transport);
        if ($devMode) {
            $server->inDevMode();
        }

        return [$server->handle(new Server('test', '1.0.0')), $transport->getOutput()];
    }

    /**
     * @param resource $output
     */
    private function stdio(\Closure $tool, $output, ?int $id = 1): Response
    {
        $input = fopen('php://memory', 'w+');
        fwrite($input, json_encode($this->message(['progressToken' => 'abc'], [], $id)) . "\n");
        rewind($input);

        return $this->server($this->progressTool($tool))->withTransport(new StdioTransport($input, $output))
            ->handle(new Server('test', '1.0.0'));
    }

    private function message(array $meta, array $arguments, ?int $id): array
    {
        $message = ['jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => [
            'name' => 'tool',
            'arguments' => $arguments,
            '_meta' => $meta + [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => [],
            ],
        ]];

        return $id === null ? $message : $message + ['id' => $id];
    }

    private function progressTool(\Closure|ProgressTool $tool): ProgressTool
    {
        return $tool instanceof \Closure ? new ProgressTool($tool) : $tool;
    }

    private function server(mixed $tool, ?\Closure $beforeGet = null, ?\Closure $beforeList = null): McpServer
    {
        $tools = $this->createStub(ToolsContainer::class);
        $tools->method('has')->willReturn(true);
        $tools->method('list')->willReturnCallback(static function () use ($beforeList): array {
            $beforeList?->__invoke();

            return [];
        });
        $tools->method('get')->willReturnCallback(static function () use ($tool, $beforeGet): mixed {
            $beforeGet?->__invoke();

            return $tool;
        });
        $procedure = new ToolsProcedure($tools, logger: $this->logger);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturn($procedure);

        return new McpServer(new McpProtocol(null, $procedure, null, null, $container), new RequestFactory());
    }

    /**
     * @return array[] The messages in a piece of an event stream.
     */
    private function events(string $stream): array
    {
        return array_map(
            static fn (string $event): array => json_decode(substr($event, 6), true, flags: JSON_THROW_ON_ERROR),
            array_filter(explode("\n\n", $stream))
        );
    }
}
