<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\McpServer\Contract\NotificationEmitter;
use Alcedo\Rml\McpServer\Contract\NotificationQueue;
use Alcedo\Rml\McpServer\Contract\StreamingTransport;
use Alcedo\Rml\McpServer\Contract\Transport;
use Alcedo\Rml\McpServer\Exception\EndOfInputException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;
use Alcedo\Rml\McpServer\Notification\InMemoryNotificationEmitter;
use Alcedo\Rml\McpServer\Subscription\Subscription;
use Alcedo\Rml\McpServer\Tests\Fixtures\SubscriptionServer;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use Nyholm\Psr7\Request as HttpRequest;
use Nyholm\Psr7\Response as HttpResponse;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Follows "subscriptions/listen" streams message by message, as a client sees them: over
 * HTTP, and on stdio with a server process of its own.
 */
class SubscriptionTest extends TestCase
{
    private const array META = [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => [],
    ];

    private const string ID = 'io.modelcontextprotocol/subscriptionId';

    /** @var resource|null */
    private $process = null;

    /** @var resource[] */
    private array $pipes = [];

    protected function tearDown(): void
    {
        if ($this->process !== null) {
            array_map('fclose', array_filter($this->pipes, 'is_resource'));
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }

    public function testTheServerAdvertisesChangeNotificationsItCanDeliver(): void
    {
        $body = $this->http('server/discover', [], new InMemoryNotificationEmitter())->getBody();

        self::assertSame(
            ['tools' => ['listChanged' => true]],
            json_decode((string) $body, true)['result']['capabilities']
        );
    }

    public function testHttpSendsTheAcknowledgmentAndThenTheNotificationsAsEvents(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $response = $this->http('subscriptions/listen', [
            'notifications' => ['toolsListChanged' => true, 'promptsListChanged' => true],
        ], $emitter);
        $emitter->emit(Notification::toolsListChanged());
        $emitter->emit(Notification::promptsListChanged());
        $emitter->emit(Notification::toolsListChanged());
        $body = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('no', $response->getHeaderLine('X-Accel-Buffering'));
        // The server has no prompts, so it neither agrees to send their changes nor does so.
        self::assertSame([[
            'jsonrpc' => '2.0',
            'method' => 'notifications/subscriptions/acknowledged',
            'params' => ['_meta' => [self::ID => 1], 'notifications' => ['toolsListChanged' => true]],
        ]], $this->events($body->read(8192)));
        $changed = [
            'jsonrpc' => '2.0',
            'method' => 'notifications/tools/list_changed',
            'params' => ['_meta' => [self::ID => 1]],
        ];
        self::assertSame([$changed, $changed], $this->events($body->read(8192)));
        self::assertFalse($body->eof());
    }

    public function testAnAcknowledgmentOfNothingCarriesAnEmptyObject(): void
    {
        $body = $this->http('subscriptions/listen', ['notifications' => []], new InMemoryNotificationEmitter())->getBody();

        self::assertStringContainsString('"notifications":{}', $body->read(8192));
    }

    public function testHttpEndsWithTheResponseWhenTheServerEndsTheSubscription(): void
    {
        $body = $this->http('subscriptions/listen', ['notifications' => []], new InMemoryNotificationEmitter(), 30)
            ->getBody();

        $events = $this->events($body->getContents());

        self::assertTrue($body->eof());
        self::assertCount(2, $events);
        self::assertSame([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => ['resultType' => 'complete', '_meta' => [
                'io.modelcontextprotocol/serverInfo' => ['name' => 'test', 'version' => '1.0.0'],
                self::ID => 1,
            ]],
        ], $events[1]);
    }

    public function testHttpSendsKeepAliveCommentsWhileThereIsNothingElse(): void
    {
        $body = $this->http('subscriptions/listen', ['notifications' => []], new InMemoryNotificationEmitter(), null, 20)
            ->getBody();
        $body->read(8192);

        self::assertSame(":\n\n", $body->read(8192));
        self::assertSame(":\n\n", $body->read(8192));
    }

    public function testReadingInSmallPiecesLosesNothing(): void
    {
        $body = $this->http('subscriptions/listen', ['notifications' => []], new InMemoryNotificationEmitter(), 20)
            ->getBody();

        $contents = '';
        while (!$body->eof()) {
            $contents .= $body->read(7);
        }

        self::assertCount(2, $this->events($contents));
        self::assertSame(strlen($contents), $body->tell());
    }

    public function testClosingTheHttpStreamCancelsTheSubscription(): void
    {
        $body = $this->http('subscriptions/listen', ['notifications' => []], new InMemoryNotificationEmitter())->getBody();

        $body->close();

        self::assertTrue($body->eof());
        self::assertSame('', $body->read(8192));
    }

    public function testAClientThatDoesNotAcceptEventStreamsGets406(): void
    {
        $response = $this->http(
            'subscriptions/listen',
            ['notifications' => []],
            new InMemoryNotificationEmitter(),
            accept: 'application/json'
        );

        self::assertSame(406, $response->getStatusCode());
        self::assertSame(-32600, json_decode((string) $response->getBody(), true)['error']['code']);
    }

    #[TestWith([[]])]
    #[TestWith([['notifications' => 'x']])]
    #[TestWith([['notifications' => ['resourceSubscriptions' => 'x']]])]
    public function testABadFilterIsAnsweredWithAnOrdinaryError(array $params): void
    {
        $response = $this->http('subscriptions/listen', $params, new InMemoryNotificationEmitter());

        self::assertSame(-32602, json_decode((string) $response->getBody(), true)['error']['code']);
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
    }

    public function testAFailingQueueEndsTheSubscription(): void
    {
        $queue = $this->createStub(NotificationQueue::class);
        $queue->method('drain')->willThrowException(new \RuntimeException('cache down'));
        $emitter = $this->createStub(NotificationEmitter::class);
        $emitter->method('subscribe')->willReturn($queue);

        $events = $this->events(
            $this->http('subscriptions/listen', ['notifications' => []], $emitter)->getBody()->getContents()
        );

        self::assertCount(2, $events);
        self::assertSame('complete', $events[1]['result']['resultType']);
    }

    public function testANotificationTheClientDidNotAskForIsNotSentWhateverTheQueueReturns(): void
    {
        $queue = $this->createStub(NotificationQueue::class);
        $queue->method('drain')->willReturn([
            Notification::toolsListChanged(),
            new Notification('notifications/progress', ['progress' => 1]),
        ]);
        $emitter = $this->createStub(NotificationEmitter::class);
        $emitter->method('subscribe')->willReturn($queue);

        $body = $this->http('subscriptions/listen', ['notifications' => []], $emitter, 20)->getBody();

        self::assertCount(2, $this->events($body->getContents()));
    }

    public function testANotificationThatCannotBeEncodedIsLeftOut(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $body = $this->http('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], $emitter)->getBody();
        $body->read(8192);

        $emitter->emit(new Notification('notifications/tools/list_changed', ['x' => "\xff"]));
        $emitter->emit(Notification::toolsListChanged());

        self::assertCount(1, $this->events($body->read(8192)));
    }

    public function testATransportThatCannotStreamHasNoSubscriptions(): void
    {
        $answers = [];
        foreach (['server/discover', 'subscriptions/listen'] as $method) {
            $transport = $this->createStub(Transport::class);
            $transport->method('read')->willReturn(
                new Request($method, ['_meta' => self::META] + ($method === 'server/discover' ? [] : ['notifications' => []]), 1)
            );
            $answers[] = SubscriptionServer::create(new InMemoryNotificationEmitter())
                ->withTransport($transport)
                ->handle(new Server('test', '1.0.0'));
        }

        self::assertStringContainsString('"capabilities":{"tools":{}}', json_encode($answers[0]));
        self::assertSame(-32601, $answers[1]->error()->code());
    }

    public function testAReusedServerFollowsTheTransportOfEachRequest(): void
    {
        $server = SubscriptionServer::create(new InMemoryNotificationEmitter());
        $plain = fn (): Transport => $this->createStub(Transport::class);
        $streaming = fn (): Transport => $this->createStub(StreamingTransport::class);

        $capabilities = [];
        foreach ([$plain, $streaming, $plain] as $create) {
            $transport = $create();
            $transport->method('read')->willReturnOnConsecutiveCalls(
                new Request('server/discover', ['_meta' => self::META], 1),
                new Request('subscriptions/listen', ['_meta' => self::META, 'notifications' => []], 2)
            );
            $server->withTransport($transport);
            $discovery = json_decode(json_encode($server->handle(new Server('test', '1.0.0'))), true);
            $capabilities[] = $discovery['result']['capabilities']['tools'];
            $capabilities[] = $server->handle(new Server('test', '1.0.0'))->error()?->code();
        }

        self::assertSame([[], -32601, ['listChanged' => true], null, [], -32601], $capabilities);
    }

    public function testADroppedSubscriptionClosesItsQueue(): void
    {
        $subscription = new Subscription(new SubscriptionFilter(), $this->queueThatMustBeClosed());

        unset($subscription);
    }

    public function testStdioStopsNormallyWhenTheClientIsGone(): void
    {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $transport = new StdioTransport($server, $server);
        $subscription = new Subscription(
            new SubscriptionFilter(toolsListChanged: true),
            $this->queueThatMustBeClosed([Notification::toolsListChanged()])
        );
        $subscription->open(1);
        $transport->stream($subscription);
        fclose($client);

        $this->expectException(EndOfInputException::class);
        @$transport->read();
    }

    public function testStdioReportsAnOutputThatFailsWhileTheInputIsOpen(): void
    {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        [$reader, $output] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $transport = new StdioTransport($server, $output);
        $subscription = new Subscription(
            new SubscriptionFilter(toolsListChanged: true),
            $this->queueThatMustBeClosed([Notification::toolsListChanged()])
        );
        $subscription->open(1);
        $transport->stream($subscription);
        fclose($reader);

        try {
            @$transport->read();
            self::fail('No exception');
        } catch (OutputWriteFailedException) {
            self::assertTrue($subscription->hasEnded());
        }
        fclose($client);
    }

    private function queueThatMustBeClosed(array $notifications = []): NotificationQueue
    {
        $queue = $this->createMock(NotificationQueue::class);
        $queue->method('drain')->willReturn($notifications);
        $queue->expects(self::once())->method('close');

        return $queue;
    }

    public function testStdioSendsNotificationsWithoutWaitingForInput(): void
    {
        $this->start();
        $this->send('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], 'listen');

        $acknowledgment = $this->receive();
        self::assertSame('notifications/subscriptions/acknowledged', $acknowledgment['method']);
        self::assertSame('listen', $acknowledgment['params']['_meta'][self::ID]);

        // Another request is still answered, and the change it makes is sent on its own.
        $this->send('tools/call', ['name' => 'touch'], 2);
        self::assertSame(2, $this->receive()['id']);
        self::assertSame([
            'jsonrpc' => '2.0',
            'method' => 'notifications/tools/list_changed',
            'params' => ['_meta' => [self::ID => 'listen']],
        ], $this->receive());
    }

    public function testStdioKeepsConcurrentSubscriptionsApart(): void
    {
        $this->start();
        // 1 and "1" are different ids.
        $this->send('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], 1);
        $this->send('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], '1');
        $this->receive();
        $this->receive();

        $this->send('tools/call', ['name' => 'touch'], 2);
        $this->receive();
        self::assertSame(1, $this->receive()['params']['_meta'][self::ID]);
        self::assertSame('1', $this->receive()['params']['_meta'][self::ID]);

        $this->send('notifications/cancelled', ['requestId' => 1], null);
        $this->send('tools/call', ['name' => 'touch'], 3);
        self::assertSame(3, $this->receive()['id']);
        self::assertSame('1', $this->receive()['params']['_meta'][self::ID]);
        $this->assertNothingIsReceived();
    }

    public function testStdioIgnoresACancellationItCannotUse(): void
    {
        $this->start();
        $this->send('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], 1);
        $this->receive();

        foreach ([['requestId' => 99], ['requestId' => ['x']], ['reason' => 'x']] as $params) {
            $this->send('notifications/cancelled', $params, null);
        }
        $this->send('tools/call', ['name' => 'touch'], 2);

        self::assertSame(2, $this->receive()['id']);
        self::assertSame('notifications/tools/list_changed', $this->receive()['method']);
    }

    public function testStdioDoesNotTakeAHugeNumberForAnotherId(): void
    {
        $this->start();
        $this->send('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], 0);
        $this->receive();

        // As an integer, this would be 0.
        $this->send('notifications/cancelled', ['requestId' => 1e300], null);
        $this->send('tools/call', ['name' => 'touch'], 2);

        self::assertSame(2, $this->receive()['id']);
        self::assertSame('notifications/tools/list_changed', $this->receive()['method']);

        $this->send('notifications/cancelled', ['requestId' => -0.0], null);
        $this->send('tools/call', ['name' => 'touch'], 3);
        self::assertSame(3, $this->receive()['id']);
        $this->assertNothingIsReceived();
    }

    public function testStdioEndsSubscriptionsWithAResponseWhenTheInputCloses(): void
    {
        $this->start();
        $this->send('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], 1);
        $this->receive();

        fclose($this->pipes[0]);

        $this->assertSubscriptionEnds();
        self::assertFalse(fgets($this->pipes[1]));
    }

    public function testStdioEndsSubscriptionsAfterTheMaximumDurationAndServesOn(): void
    {
        $this->start(50);
        $this->send('subscriptions/listen', ['notifications' => []], 1);
        $this->receive();

        $this->assertSubscriptionEnds();
        $this->send('server/discover', [], 2);
        self::assertSame(2, $this->receive()['id']);
    }

    public function testListeningWithoutAnIdOpensNothing(): void
    {
        $this->start();
        $this->send('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], null);
        $this->send('tools/call', ['name' => 'touch'], 2);

        self::assertSame(2, $this->receive()['id']);
        $this->assertNothingIsReceived();
    }

    private function assertSubscriptionEnds(): void
    {
        $response = $this->receive();
        self::assertSame(1, $response['id']);
        self::assertSame('complete', $response['result']['resultType']);
        self::assertSame(1, $response['result']['_meta'][self::ID]);
        $cancelled = $this->receive();
        self::assertSame('notifications/cancelled', $cancelled['method']);
        self::assertSame(1, $cancelled['params']['requestId']);
    }

    private function assertNothingIsReceived(): void
    {
        $read = [$this->pipes[1]];
        $none = null;
        // Ten times the poll interval of the server.
        self::assertSame(0, stream_select($read, $none, $none, 0, 100_000));
    }

    private function start(?int $maxDurationMs = null): void
    {
        $command = [PHP_BINARY, __DIR__ . '/Fixtures/stdio-subscription-server.php'];
        if ($maxDurationMs !== null) {
            $command[] = (string) $maxDurationMs;
        }
        $this->process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], STDERR], $this->pipes);
    }

    private function send(string $method, array $params, int|string|null $id): void
    {
        $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params + ['_meta' => self::META]];
        fwrite($this->pipes[0], json_encode($id === null ? $message : $message + ['id' => $id]) . "\n");
    }

    private function receive(): array
    {
        // Fails instead of hanging if the server does not send anything.
        $read = [$this->pipes[1]];
        $none = null;
        self::assertSame(1, stream_select($read, $none, $none, 5), 'The server sent nothing');

        return json_decode(fgets($this->pipes[1]), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array[] The messages in a piece of an event stream.
     */
    private function events(string $stream): array
    {
        $events = [];
        foreach (explode("\n\n", $stream) as $event) {
            if (str_starts_with($event, 'data: ')) {
                $events[] = json_decode(substr($event, 6), true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $events;
    }

    private function http(
        string $method,
        array $params,
        NotificationEmitter $emitter,
        ?int $maxDurationMs = null,
        int $keepAliveMs = 15_000,
        string $accept = 'application/json, text/event-stream'
    ): ResponseInterface {
        $transport = new HttpTransport(new HttpRequest('POST', 'http://localhost/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => $accept,
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => $method,
        ], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params + ['_meta' => self::META],
        ])), new HttpResponse(headers: ['Content-Type' => 'application/json']), keepAliveMs: $keepAliveMs);
        SubscriptionServer::create($emitter, $maxDurationMs)->withTransport($transport)->handle(new Server('test', '1.0.0'));

        return $transport->getOutput();
    }
}
