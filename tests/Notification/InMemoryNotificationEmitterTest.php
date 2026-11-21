<?php

namespace Alcedo\Rml\McpServer\Tests\Notification;

use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;
use Alcedo\Rml\McpServer\Notification\InMemoryNotificationEmitter;
use PHPUnit\Framework\TestCase;

class InMemoryNotificationEmitterTest extends TestCase
{
    public function testDrainReturnsNothingWhenNoneWasEmitted(): void
    {
        $emitter = new InMemoryNotificationEmitter();

        self::assertSame([], $emitter->drain(new SubscriptionFilter(toolsListChanged: true)));
    }

    public function testDrainReturnsAnEmittedNotificationMatchingTheFilter(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $notification = Notification::toolsListChanged();
        $emitter->emit($notification);

        $drained = $emitter->drain(new SubscriptionFilter(toolsListChanged: true));

        self::assertSame([$notification], $drained);
    }

    public function testDrainOmitsANotificationNotMatchingTheFilter(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $emitter->emit(Notification::toolsListChanged());

        self::assertSame([], $emitter->drain(new SubscriptionFilter(promptsListChanged: true)));
    }

    public function testDrainRemovesMatchedNotificationsSoTheyAreNotReturnedTwice(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $emitter->emit(Notification::toolsListChanged());
        $filter = new SubscriptionFilter(toolsListChanged: true);

        $emitter->drain($filter);
        $second = $emitter->drain($filter);

        self::assertSame([], $second);
    }

    public function testDrainKeepsNonMatchingNotificationsPendingForALaterDrain(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $toolsNotification = Notification::toolsListChanged();
        $promptsNotification = Notification::promptsListChanged();
        $emitter->emit($toolsNotification);
        $emitter->emit($promptsNotification);

        $toolsOnly = $emitter->drain(new SubscriptionFilter(toolsListChanged: true));
        $promptsOnly = $emitter->drain(new SubscriptionFilter(promptsListChanged: true));

        self::assertSame([$toolsNotification], $toolsOnly);
        self::assertSame([$promptsNotification], $promptsOnly);
    }

    public function testDrainMatchesResourcesListChanged(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $notification = Notification::resourcesListChanged();
        $emitter->emit($notification);

        $matching = $emitter->drain(new SubscriptionFilter(resourcesListChanged: true));

        self::assertSame([$notification], $matching);
    }

    public function testDrainMatchesResourceUpdatedByUri(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $notification = Notification::resourceUpdated('file:///notes.txt');
        $emitter->emit($notification);

        $matching = $emitter->drain(new SubscriptionFilter(resourceSubscriptions: ['file:///notes.txt']));
        $nonMatching = $emitter->drain(new SubscriptionFilter(resourceSubscriptions: ['file:///other.txt']));

        self::assertSame([$notification], $matching);
        self::assertSame([], $nonMatching);
    }

    public function testDrainIgnoresAnUnknownNotificationMethod(): void
    {
        $emitter = new InMemoryNotificationEmitter();
        $emitter->emit(new Notification('notifications/subscriptions/acknowledged'));

        self::assertSame([], $emitter->drain(new SubscriptionFilter(
            toolsListChanged: true,
            promptsListChanged: true,
            resourcesListChanged: true,
            resourceSubscriptions: ['file:///notes.txt']
        )));
    }
}
