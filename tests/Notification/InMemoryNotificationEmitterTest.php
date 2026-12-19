<?php

namespace Alcedo\Rml\McpServer\Tests\Notification;

use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;
use Alcedo\Rml\McpServer\Notification\InMemoryNotificationEmitter;
use PHPUnit\Framework\TestCase;

class InMemoryNotificationEmitterTest extends TestCase
{
    public function testAQueueReceivesOnlyWhatItsFilterMatchesAndOnlyOnce(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $queue = $emitter->subscribe(new SubscriptionFilter(toolsListChanged: true));
        $tools = Notification::toolsListChanged();

        $emitter->emit($tools);
        $emitter->emit(Notification::promptsListChanged());

        self::assertSame([$tools], $queue->drain());
        self::assertSame([], $queue->drain());
    }

    public function testEveryQueueReceivesTheNotification(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $first = $emitter->subscribe(new SubscriptionFilter(toolsListChanged: true));
        $second = $emitter->subscribe(new SubscriptionFilter(toolsListChanged: true));
        $tools = Notification::toolsListChanged();

        $emitter->emit($tools);

        self::assertSame([$tools], $first->drain());
        self::assertSame([$tools], $second->drain());
    }

    public function testNotificationsFromBeforeTheSubscriptionAreNotDelivered(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $emitter->emit(Notification::toolsListChanged());

        self::assertSame([], $emitter->subscribe(new SubscriptionFilter(toolsListChanged: true))->drain());
    }

    public function testAClosedQueueReceivesNothing(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $queue = $emitter->subscribe(new SubscriptionFilter(toolsListChanged: true));
        $emitter->emit(Notification::toolsListChanged());

        $queue->close();
        $emitter->emit(Notification::toolsListChanged());

        self::assertSame([], $queue->drain());
    }

    public function testAnAbandonedQueueIsReleased(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $queue = \WeakReference::create($emitter->subscribe(new SubscriptionFilter(toolsListChanged: true)));

        self::assertNull($queue->get());
        $emitter->emit(Notification::toolsListChanged());
    }
}
