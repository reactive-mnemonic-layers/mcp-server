<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;
use PHPUnit\Framework\TestCase;

class NotificationTest extends TestCase
{
    public function testConstructorAssignsMethodAndParams(): void
    {
        $notification = new Notification('custom/method', ['foo' => 'bar']);

        self::assertSame('custom/method', $notification->method());
        self::assertSame(['foo' => 'bar'], $notification->params);
    }

    public function testJsonSerializeOmitsParamsWhenEmpty(): void
    {
        $notification = new Notification('custom/method');

        self::assertSame([
            'jsonrpc' => '2.0',
            'method' => 'custom/method',
        ], $notification->jsonSerialize());
    }

    public function testJsonSerializeIncludesParamsWhenSet(): void
    {
        $notification = new Notification('custom/method', ['foo' => 'bar']);

        self::assertSame([
            'jsonrpc' => '2.0',
            'method' => 'custom/method',
            'params' => ['foo' => 'bar'],
        ], $notification->jsonSerialize());
    }

    public function testToolsListChanged(): void
    {
        self::assertSame('notifications/tools/list_changed', Notification::toolsListChanged()->method());
    }

    public function testPromptsListChanged(): void
    {
        self::assertSame('notifications/prompts/list_changed', Notification::promptsListChanged()->method());
    }

    public function testResourcesListChanged(): void
    {
        self::assertSame('notifications/resources/list_changed', Notification::resourcesListChanged()->method());
    }

    public function testResourceUpdatedCarriesTheUri(): void
    {
        $notification = Notification::resourceUpdated('file:///notes.txt');

        self::assertSame('notifications/resources/updated', $notification->method());
        self::assertSame(['uri' => 'file:///notes.txt'], $notification->params);
    }

    public function testSubscriptionsAcknowledgedCarriesTheFilter(): void
    {
        $filter = new SubscriptionFilter(toolsListChanged: true);

        $notification = Notification::subscriptionsAcknowledged($filter);

        self::assertSame('notifications/subscriptions/acknowledged', $notification->method());
        self::assertSame(['notifications' => $filter], $notification->params);
        self::assertSame([
            'jsonrpc' => '2.0',
            'method' => 'notifications/subscriptions/acknowledged',
            'params' => ['notifications' => ['toolsListChanged' => true]],
        ], json_decode(json_encode($notification), true));
    }

    public function testWithSubscriptionIdKeepsOtherParamsAndMeta(): void
    {
        $notification = new Notification('notifications/resources/updated', ['uri' => 'a', '_meta' => [
            'x/y' => 1,
            'io.modelcontextprotocol/subscriptionId' => 'forged',
        ]]);

        self::assertEquals(
            ['uri' => 'a', '_meta' => ['x/y' => 1, 'io.modelcontextprotocol/subscriptionId' => 7]],
            $notification->withSubscriptionId(7)->params
        );
    }
}
