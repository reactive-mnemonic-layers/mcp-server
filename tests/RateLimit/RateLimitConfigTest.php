<?php

namespace Alcedo\Rml\McpServer\Tests\RateLimit;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\RateLimit\RateLimitConfig;
use Alcedo\Rml\McpServer\RateLimit\RateLimitPolicy;
use Alcedo\Rml\McpServer\RateLimit\RateLimitScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RateLimitConfigTest extends TestCase
{
    public function testConstructorAppliesItsDefaults(): void
    {
        $config = new RateLimitConfig(10, 60);

        self::assertSame(10, $config->limit);
        self::assertSame(60, $config->intervalSeconds);
        self::assertSame(RateLimitPolicy::FIXED_WINDOW, $config->policy);
        self::assertNull($config->burst);
        self::assertSame(RateLimitScope::PER_TOOL_CLIENT, $config->scope);
    }

    public function testConstructorAcceptsEveryExplicitValue(): void
    {
        $config = new RateLimitConfig(
            limit: 5,
            interval: 'hour',
            policy: RateLimitPolicy::TOKEN_BUCKET,
            burst: 2,
            scope: RateLimitScope::GLOBAL
        );

        self::assertSame(5, $config->limit);
        self::assertSame(3600, $config->intervalSeconds);
        self::assertSame(RateLimitPolicy::TOKEN_BUCKET, $config->policy);
        self::assertSame(2, $config->burst);
        self::assertSame(RateLimitScope::GLOBAL, $config->scope);
    }

    public static function namedIntervalProvider(): array
    {
        return [
            'minute' => ['minute', 60],
            'hour' => ['hour', 3600],
            'day' => ['day', 86400],
        ];
    }

    #[DataProvider('namedIntervalProvider')]
    public function testConstructorNormalizesANamedInterval(string $interval, int $expectedSeconds): void
    {
        $config = new RateLimitConfig(1, $interval);

        self::assertSame($expectedSeconds, $config->intervalSeconds);
    }

    public function testConstructorAcceptsANumericStringIntervalAsSeconds(): void
    {
        // A config built from an external source (an env var, a JSON/YAML config
        // file, a database row) commonly carries every scalar as a string.
        $config = new RateLimitConfig(1, '60');

        self::assertSame(60, $config->intervalSeconds);
    }

    public function testConstructorAcceptsAnExplicitlySignedNumericStringInterval(): void
    {
        $config = new RateLimitConfig(1, '+60');

        self::assertSame(60, $config->intervalSeconds);
    }

    public function testConstructorRejectsANegativeNumericStringIntervalWithTheSamePositiveNumberMessage(): void
    {
        // Before the fix, ctype_digit('-5') is false, so this fell through to the
        // "unrecognized named window" branch with a misleading message implying
        // the value should have been a word like "minute".
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a positive number of seconds');

        new RateLimitConfig(1, '-5');
    }

    public function testConstructorRejectsANonPositiveNumericStringInterval(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a positive number of seconds');

        new RateLimitConfig(1, '0');
    }

    public function testConstructorRejectsALimitBelowOne(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit must be at least 1');

        new RateLimitConfig(0, 60);
    }

    public function testConstructorRejectsABurstBelowOne(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit burst must be at least 1');

        new RateLimitConfig(10, 60, burst: 0);
    }

    public function testConstructorRejectsANonPositiveSecondsInterval(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a positive number of seconds');

        new RateLimitConfig(10, 0);
    }

    public function testConstructorRejectsAnUnrecognizedNamedInterval(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Unrecognized rate limit interval "fortnight"');

        new RateLimitConfig(10, 'fortnight');
    }

    public function testConstructorAcceptsAWhitespacePaddedNumericStringInterval(): void
    {
        $config = new RateLimitConfig(1, ' 60 ');

        self::assertSame(60, $config->intervalSeconds);
    }

    public function testConstructorRejectsADecimalIntervalWithANumberSpecificMessageNotTheNamedWindowOne(): void
    {
        // Before the fix, a decimal string failed the digit-only check and fell
        // through to the "unrecognized named window" branch, implying a word like
        // "minute" was expected -- misleading for a config template that produced a
        // slightly malformed number rather than a typo'd named window.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a whole number of seconds');

        new RateLimitConfig(1, '60.5');
    }

    public function testConstructorRejectsAnOutOfRangeNumericStringIntervalInsteadOfSilentlyClampingIt(): void
    {
        // Before the fix, (int) "99999999999999999999" silently clamped to
        // PHP_INT_MAX instead of being rejected, accepting a ~292-billion-year
        // window with no signal the input was malformed.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a whole number of seconds');

        new RateLimitConfig(1, '99999999999999999999');
    }

    public function testConstructorAcceptsAWholeNumberFloatIntervalAsSeconds(): void
    {
        // A config built from a JSON/YAML number literal (e.g. `interval: 90.0`)
        // commonly carries a whole-number interval as a float rather than an int.
        $config = new RateLimitConfig(1, 90.0);

        self::assertSame(90, $config->intervalSeconds);
    }

    public function testConstructorRejectsAFractionalFloatIntervalInsteadOfSilentlyTruncatingIt(): void
    {
        // Before the fix, the constructor's `int|string $interval` parameter type
        // made PHP itself silently coerce a fractional float like 90.5 down to the
        // int 90 (emitting only a deprecation notice, not an exception) before this
        // validation logic ever ran -- bypassing the "must be a whole number of
        // seconds" check entirely and granting a shorter window than configured.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a whole number of seconds');

        new RateLimitConfig(1, 90.5);
    }

    public function testConstructorRejectsANonPositiveFloatInterval(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a positive number of seconds');

        new RateLimitConfig(1, 0.0);
    }
}
