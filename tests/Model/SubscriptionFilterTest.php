<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Model\SubscriptionFilter;
use PHPUnit\Framework\TestCase;

class SubscriptionFilterTest extends TestCase
{
    public function testDefaultsToNothingOptedIn(): void
    {
        $filter = new SubscriptionFilter();

        self::assertFalse($filter->toolsListChanged);
        self::assertFalse($filter->promptsListChanged);
        self::assertFalse($filter->resourcesListChanged);
        self::assertSame([], $filter->resourceSubscriptions);
    }

    public function testFromArrayReadsEveryField(): void
    {
        $filter = SubscriptionFilter::fromArray([
            'toolsListChanged' => true,
            'promptsListChanged' => true,
            'resourcesListChanged' => true,
            'resourceSubscriptions' => ['file:///notes.txt'],
        ]);

        self::assertTrue($filter->toolsListChanged);
        self::assertTrue($filter->promptsListChanged);
        self::assertTrue($filter->resourcesListChanged);
        self::assertSame(['file:///notes.txt'], $filter->resourceSubscriptions);
    }

    public function testFromArrayDefaultsMissingFields(): void
    {
        $filter = SubscriptionFilter::fromArray([]);

        self::assertFalse($filter->toolsListChanged);
        self::assertSame([], $filter->resourceSubscriptions);
    }

    public function testJsonSerializeWithNothingOptedInIsEmpty(): void
    {
        $filter = new SubscriptionFilter();

        self::assertSame([], $filter->jsonSerialize());
    }

    public function testJsonSerializeIncludesEverySetField(): void
    {
        $filter = new SubscriptionFilter(
            toolsListChanged: true,
            promptsListChanged: true,
            resourcesListChanged: true,
            resourceSubscriptions: ['file:///notes.txt']
        );

        self::assertSame([
            'toolsListChanged' => true,
            'promptsListChanged' => true,
            'resourcesListChanged' => true,
            'resourceSubscriptions' => ['file:///notes.txt'],
        ], $filter->jsonSerialize());
    }

    public function testSubscribesToResourceChecksTheUriList(): void
    {
        $filter = new SubscriptionFilter(resourceSubscriptions: ['file:///notes.txt']);

        self::assertTrue($filter->subscribesToResource('file:///notes.txt'));
        self::assertFalse($filter->subscribesToResource('file:///other.txt'));
    }

    public function testIntersectKeepsOnlyWhatBothFiltersAgreeOn(): void
    {
        $requested = new SubscriptionFilter(
            toolsListChanged: true,
            promptsListChanged: true,
            resourceSubscriptions: ['file:///a.txt', 'file:///b.txt']
        );
        $supported = new SubscriptionFilter(
            toolsListChanged: true,
            resourcesListChanged: true,
            resourceSubscriptions: ['file:///b.txt']
        );

        $result = $requested->intersect($supported);

        self::assertTrue($result->toolsListChanged);
        self::assertFalse($result->promptsListChanged);
        self::assertFalse($result->resourcesListChanged);
        self::assertSame(['file:///b.txt'], $result->resourceSubscriptions);
    }
}
