<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\McpServer\Contract\NotificationEmitter;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;
use Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure;
use Alcedo\Rml\McpServer\Result\SubscriptionsListenResult;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SubscriptionsProcedureTest extends TestCase
{
    private NotificationEmitter|MockObject $emitter;

    protected function setUp(): void
    {
        $this->emitter = $this->createMock(NotificationEmitter::class);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetProceduresMapExposesListen(): void
    {
        $server = new Server('default', '1.0.0');
        $procedure = new SubscriptionsProcedure($this->emitter);

        self::assertSame([
            'subscriptions/listen' => [SubscriptionsProcedure::class, 'listen'],
        ], $procedure->getProceduresMap($server));
    }

    public function testListenDrainsNotificationsMatchingTheRequestedFilter(): void
    {
        $pending = Notification::toolsListChanged();
        $this->emitter->expects(self::once())
            ->method('drain')
            ->with(self::callback(fn (SubscriptionFilter $filter): bool => $filter->toolsListChanged))
            ->willReturn([$pending]);

        $procedure = new SubscriptionsProcedure($this->emitter);

        $result = $procedure->listen([], ['toolsListChanged' => true]);

        self::assertInstanceOf(SubscriptionsListenResult::class, $result);
        $notifications = $result->pendingNotifications();
        self::assertCount(2, $notifications);
        self::assertSame('notifications/subscriptions/acknowledged', $notifications[0]->method());
        self::assertSame($pending, $notifications[1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testListenAcknowledgesTheRequestedFilter(): void
    {
        $this->emitter->method('drain')->willReturn([]);
        $procedure = new SubscriptionsProcedure($this->emitter);

        $result = $procedure->listen([], ['toolsListChanged' => true, 'promptsListChanged' => true]);

        $acknowledgement = $result->pendingNotifications()[0];
        self::assertSame(
            ['notifications' => ['toolsListChanged' => true, 'promptsListChanged' => true]],
            json_decode(json_encode($acknowledgement), true)['params']
        );
    }

    public function testListenDefaultsToAnEmptyFilterWhenNoneIsGiven(): void
    {
        $this->emitter->expects(self::once())
            ->method('drain')
            ->with(self::callback(fn (SubscriptionFilter $filter): bool => !$filter->toolsListChanged
                && !$filter->promptsListChanged
                && !$filter->resourcesListChanged
                && $filter->resourceSubscriptions === []))
            ->willReturn([]);
        $procedure = new SubscriptionsProcedure($this->emitter);

        $procedure->listen([]);

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testListenAssignsIncrementingSubscriptionIds(): void
    {
        $this->emitter->method('drain')->willReturn([]);
        $procedure = new SubscriptionsProcedure($this->emitter);

        $first = $procedure->listen([]);
        $second = $procedure->listen([]);

        self::assertSame(1, $first->subscriptionId());
        self::assertSame(2, $second->subscriptionId());
    }
}
