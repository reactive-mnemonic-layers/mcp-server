<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Model\Notification;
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

    public function testJsonSerializeWithNothingOptedInIsAnEmptyObject(): void
    {
        $filter = new SubscriptionFilter();

        self::assertSame('{}', json_encode($filter));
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

    public function testFromArrayTreatsATruthyNonBooleanStringAsFalse(): void
    {
        // A loosely-typed client could send "false" as a JSON string (e.g. a stringified
        // form field) intending to opt out. PHP's (bool) cast would turn that non-empty
        // string into true; fromArray() must only treat the literal boolean true as opting in.
        $filter = SubscriptionFilter::fromArray(['toolsListChanged' => 'false']);

        self::assertFalse($filter->toolsListChanged);
    }

    public function testMatchesOnlyWhatWasOptedIn(): void
    {
        $filter = new SubscriptionFilter(promptsListChanged: true, resourceSubscriptions: ['file:///a']);

        self::assertTrue($filter->matches(Notification::promptsListChanged()));
        self::assertTrue($filter->matches(Notification::resourceUpdated('file:///a')));
        self::assertFalse($filter->matches(Notification::resourceUpdated('file:///b')));
        self::assertFalse($filter->matches(new Notification('notifications/resources/updated')));
        self::assertFalse($filter->matches(Notification::toolsListChanged()));
        self::assertFalse($filter->matches(Notification::resourcesListChanged()));
        self::assertFalse($filter->matches(new Notification('notifications/progress')));
    }

    public function testUrisAreSentAsAList(): void
    {
        $filter = SubscriptionFilter::fromArray(['resourceSubscriptions' => ['x' => 'file:///a']]);

        self::assertSame('{"resourceSubscriptions":["file:\\/\\/\\/a"]}', json_encode($filter));
    }
}
