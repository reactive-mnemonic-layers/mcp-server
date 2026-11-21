<?php

namespace Alcedo\Rml\McpServer\Tests\Result;

use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Result\SubscriptionsListenResult;
use PHPUnit\Framework\TestCase;

class SubscriptionsListenResultTest extends TestCase
{
    public function testJsonSerializeWithMinimalDataCarriesOnlyTheSubscriptionId(): void
    {
        $result = new SubscriptionsListenResult('complete', 1);

        self::assertSame([
            'resultType' => 'complete',
            '_meta' => ['io.modelcontextprotocol/subscriptionId' => 1],
        ], $result->jsonSerialize());
    }

    public function testJsonSerializeIncludesPendingNotificationsWhenSet(): void
    {
        $notification = Notification::toolsListChanged();

        $result = new SubscriptionsListenResult('complete', 1, [$notification]);

        self::assertSame([
            'resultType' => 'complete',
            '_meta' => [
                'io.modelcontextprotocol/subscriptionId' => 1,
                'com.alcedo-rml/pendingNotifications' => [$notification],
            ],
        ], $result->jsonSerialize());
    }

    public function testJsonSerializeMergesAdditionalMeta(): void
    {
        $result = new SubscriptionsListenResult('complete', 1, [], ['foo' => 'bar']);

        self::assertSame([
            'resultType' => 'complete',
            '_meta' => [
                'foo' => 'bar',
                'io.modelcontextprotocol/subscriptionId' => 1,
            ],
        ], $result->jsonSerialize());
    }

    public function testSubscriptionIdAccessor(): void
    {
        $result = new SubscriptionsListenResult('complete', 'sub-1');

        self::assertSame('sub-1', $result->subscriptionId());
    }

    public function testPendingNotificationsAccessor(): void
    {
        $notification = Notification::toolsListChanged();

        $result = new SubscriptionsListenResult('complete', 1, [$notification]);

        self::assertSame([$notification], $result->pendingNotifications());
    }

    public function testPropertiesIsAlwaysEmpty(): void
    {
        $result = new SubscriptionsListenResult('complete', 1, [Notification::toolsListChanged()]);

        self::assertSame([], $result->properties());
    }
}
