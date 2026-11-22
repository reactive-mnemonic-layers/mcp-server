<?php

namespace Alcedo\Rml\McpServer\Tests\RateLimit;

use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;
use PHPUnit\Framework\TestCase;

class RateLimitContextTest extends TestCase
{
    public function testConstructorAssignsEveryProperty(): void
    {
        $context = new RateLimitContext('search', ['q' => 'hello'], ['custom' => 'meta'], 'a-hash');

        self::assertSame('search', $context->toolName);
        self::assertSame(['q' => 'hello'], $context->arguments);
        self::assertSame(['custom' => 'meta'], $context->meta);
        self::assertSame('a-hash', $context->argumentsHash);
    }

    public function testForCallCarriesTheToolNameArgumentsAndMeta(): void
    {
        $context = RateLimitContext::forCall('search', ['q' => 'hello'], ['custom' => 'meta']);

        self::assertSame('search', $context->toolName);
        self::assertSame(['q' => 'hello'], $context->arguments);
        self::assertSame(['custom' => 'meta'], $context->meta);
    }

    public function testForCallHashesTheArgumentsDeterministically(): void
    {
        $first = RateLimitContext::forCall('search', ['q' => 'hello'], []);
        $second = RateLimitContext::forCall('search', ['q' => 'hello'], []);
        $third = RateLimitContext::forCall('search', ['q' => 'goodbye'], []);

        self::assertSame($first->argumentsHash, $second->argumentsHash);
        self::assertNotSame($first->argumentsHash, $third->argumentsHash);
        self::assertSame(hash('sha256', json_encode(['q' => 'hello'])), $first->argumentsHash);
    }
}
