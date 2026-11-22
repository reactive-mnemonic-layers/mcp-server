<?php

namespace Alcedo\Rml\McpServer\Tests\Attribute;

use Alcedo\Rml\McpServer\Attribute\RateLimit;
use Alcedo\Rml\McpServer\RateLimit\RateLimitPolicy;
use Alcedo\Rml\McpServer\RateLimit\RateLimitScope;
use PHPUnit\Framework\TestCase;

class RateLimitTest extends TestCase
{
    public function testConstructorBuildsItsConfig(): void
    {
        $attribute = new RateLimit(10, 'minute', RateLimitPolicy::TOKEN_BUCKET, 2, RateLimitScope::GLOBAL);

        self::assertSame(10, $attribute->config->limit);
        self::assertSame(60, $attribute->config->intervalSeconds);
        self::assertSame(RateLimitPolicy::TOKEN_BUCKET, $attribute->config->policy);
        self::assertSame(2, $attribute->config->burst);
        self::assertSame(RateLimitScope::GLOBAL, $attribute->config->scope);
    }

    public function testIsReadableFromAnAttributedClassViaReflection(): void
    {
        $attributes = (new \ReflectionClass(RateLimitedFixture::class))->getAttributes(RateLimit::class);

        self::assertCount(1, $attributes);
        $instance = $attributes[0]->newInstance();
        self::assertSame(5, $instance->config->limit);
        self::assertSame(3600, $instance->config->intervalSeconds);
    }
}

#[RateLimit(5, 'hour')]
class RateLimitedFixture
{
}
