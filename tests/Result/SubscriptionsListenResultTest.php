<?php

namespace Alcedo\Rml\McpServer\Tests\Result;

use Alcedo\Rml\McpServer\Result\SubscriptionsListenResult;
use PHPUnit\Framework\TestCase;

class SubscriptionsListenResultTest extends TestCase
{
    public function testJsonSerializeCarriesOnlyTheSubscriptionId(): void
    {
        self::assertSame([
            'resultType' => 'complete',
            '_meta' => ['io.modelcontextprotocol/subscriptionId' => 1],
        ], new SubscriptionsListenResult('complete', 1)->jsonSerialize());
    }

    public function testAdditionalMetaCannotReplaceTheSubscriptionId(): void
    {
        $result = new SubscriptionsListenResult('complete', 'a', [
            'foo' => 'bar',
            'io.modelcontextprotocol/subscriptionId' => 'b',
        ]);

        self::assertSame('a', $result->subscriptionId());
        self::assertSame(['foo' => 'bar', 'io.modelcontextprotocol/subscriptionId' => 'a'], $result->meta());
    }
}
