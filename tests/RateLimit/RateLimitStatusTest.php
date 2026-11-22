<?php

namespace Alcedo\Rml\McpServer\Tests\RateLimit;

use Alcedo\Rml\McpServer\RateLimit\RateLimitStatus;
use PHPUnit\Framework\TestCase;

class RateLimitStatusTest extends TestCase
{
    public function testConstructorAppliesItsDefaults(): void
    {
        $status = new RateLimitStatus(true, 4, 5);

        self::assertTrue($status->allowed);
        self::assertSame(4, $status->remaining);
        self::assertSame(5, $status->limit);
        self::assertSame(0, $status->retryAfterSeconds);
        self::assertSame(0, $status->resetAt);
    }

    public function testConstructorAcceptsEveryExplicitValue(): void
    {
        $status = new RateLimitStatus(false, 0, 5, 30, 1_700_000_000);

        self::assertFalse($status->allowed);
        self::assertSame(0, $status->remaining);
        self::assertSame(5, $status->limit);
        self::assertSame(30, $status->retryAfterSeconds);
        self::assertSame(1_700_000_000, $status->resetAt);
    }
}
