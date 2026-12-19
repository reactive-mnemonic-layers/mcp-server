<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\NotificationEmitter;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Notification\InMemoryNotificationEmitter;
use Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure;
use Alcedo\Rml\McpServer\Tests\Fixtures\RecordingLogger;
use PHPUnit\Framework\TestCase;

class SubscriptionsProcedureTest extends TestCase
{
    private const array EVERYTHING = [
        'toolsListChanged' => true,
        'promptsListChanged' => true,
        'resourcesListChanged' => true,
        'resourceSubscriptions' => ['file:///a'],
    ];

    public function testGetProceduresMapExposesListen(): void
    {
        self::assertSame([
            'subscriptions/listen' => [SubscriptionsProcedure::class, 'listen'],
        ], $this->procedure([])->getProceduresMap(new Server('default', '1.0.0')));
    }

    public function testTheFilterKeepsWhatTheServerAdvertises(): void
    {
        $procedure = $this->procedure([
            'tools' => (object) ['listChanged' => true],
            'resources' => (object) ['listChanged' => true, 'subscribe' => true],
        ]);

        self::assertSame([
            'toolsListChanged' => true,
            'resourcesListChanged' => true,
            'resourceSubscriptions' => ['file:///a'],
        ], $procedure->listen([], self::EVERYTHING)->filter->jsonSerialize());
    }

    public function testTheFilterOmitsWhatTheClientDidNotAskFor(): void
    {
        $procedure = $this->procedure(['tools' => (object) ['listChanged' => true]]);

        self::assertEquals(new \stdClass(), $procedure->listen([], [])->filter->jsonSerialize());
    }

    public function testTheFilterOmitsWhatTheProcedureDoesNotSupport(): void
    {
        $procedure = $this->procedure(
            ['tools' => (object) ['listChanged' => true], 'prompts' => (object) ['listChanged' => true]],
            ['promptsListChanged']
        );

        self::assertSame(
            ['promptsListChanged' => true],
            $procedure->listen([], self::EVERYTHING)->filter->jsonSerialize()
        );
    }

    public function testCapabilitiesFollowTheSupportedNotifications(): void
    {
        $all = $this->procedure([]);
        self::assertSame(['listChanged' => true], $all->capabilitiesOf('tools'));
        self::assertSame(['listChanged' => true, 'subscribe' => true], $all->capabilitiesOf('resources'));
        self::assertSame([], $all->capabilitiesOf('completions'));

        $some = $this->procedure([], ['resourceSubscriptions']);
        self::assertSame([], $some->capabilitiesOf('tools'));
        self::assertSame(['subscribe' => true], $some->capabilitiesOf('resources'));
    }

    public function testAnInvalidFilterIsInvalidParams(): void
    {
        $this->expectException(ErrorException::class);
        $this->expectExceptionCode(-32602);

        $this->procedure([])->listen([], ['resourceSubscriptions' => [1]]);
    }

    public function testAFailingEmitterIsAnInternalErrorWithoutItsMessage(): void
    {
        $emitter = $this->createStub(NotificationEmitter::class);
        $failure = new ErrorException('redis://:pw@cache down', -32602, data: ['dsn' => 'redis://:pw@cache']);
        $emitter->method('subscribe')->willThrowException($failure);
        $logger = new RecordingLogger();
        $procedure = new SubscriptionsProcedure($emitter, logger: $logger);
        $procedure->setServer(new Server('default', '1.0.0'));

        try {
            $procedure->listen([], []);
            self::fail('No exception');
        } catch (ErrorException $exception) {
            self::assertSame(-32603, $exception->getCode());
            self::assertStringNotContainsString('redis', json_encode($exception->toError()));
        }
        self::assertCount(1, $logger->records);
    }

    public function testListenNeedsAServer(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SubscriptionsProcedure(new InMemoryNotificationEmitter())->listen([], []);
    }

    public function testAnUnknownNotificationNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Unknown notifications: tools');

        new SubscriptionsProcedure(new InMemoryNotificationEmitter(), ['tools']);
    }

    public function testAPollIntervalOfZeroIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SubscriptionsProcedure(new InMemoryNotificationEmitter(), pollIntervalMs: 0);
    }

    private function procedure(array $capabilities, ?array $supported = null): SubscriptionsProcedure
    {
        $emitter = new InMemoryNotificationEmitter();
        $procedure = $supported === null
            ? new SubscriptionsProcedure($emitter)
            : new SubscriptionsProcedure($emitter, $supported);
        $procedure->setServer(new Server('default', '1.0.0', capabilities: $capabilities));

        return $procedure;
    }
}
