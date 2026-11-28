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
            'capitalized' => ['Minute', 60],
            'upper case' => ['HOUR', 3600],
            'padded' => [' day ', 86400],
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

    public function testConstructorAcceptsAWholeNumberDecimalStringIntervalAsSeconds(): void
    {
        // "90.0" is just as much a whole number as the float 90.0 already accepted
        // above -- filter_var(..., FILTER_VALIDATE_INT) alone rejects any string
        // containing a decimal point regardless of what follows it, so this would
        // otherwise be an inconsistency between two input forms this class's own
        // docblock calls equivalent.
        $config = new RateLimitConfig(1, '90.0');

        self::assertSame(90, $config->intervalSeconds);
    }

    public function testConstructorRejectsAFractionalDecimalStringIntervalTheSameAsTheEquivalentFloat(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a whole number of seconds');

        new RateLimitConfig(1, '90.5');
    }

    public function testConstructorAcceptsAWholeNumberFloatLimitAndBurst(): void
    {
        // A config built from a JSON/YAML number literal commonly carries even a
        // small, deliberately-whole count like a call limit as a float.
        $config = new RateLimitConfig(5.0, 60, burst: 2.0);

        self::assertSame(5, $config->limit);
        self::assertSame(2, $config->burst);
    }

    public function testConstructorRejectsAFractionalFloatLimitInsteadOfSilentlyTruncatingIt(): void
    {
        // Before the fix, the constructor's plain `int $limit` parameter type made
        // PHP itself silently coerce a fractional float like 5.9 down to the int 5
        // (emitting only a deprecation notice, not an exception) before any
        // validation ever ran -- silently enforcing a stricter limit than configured.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit must be a whole number');

        new RateLimitConfig(5.9, 60);
    }

    public function testConstructorRejectsAFractionalFloatBurstInsteadOfSilentlyTruncatingIt(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit burst must be a whole number');

        new RateLimitConfig(5, 60, burst: 2.7);
    }

    public function testConstructorRejectsAnOutOfRangeFloatLimitInsteadOfSilentlyWrappingIt(): void
    {
        // A bare (int) cast of an out-of-range float silently produces a nonsense,
        // wrapped-around value rather than failing -- the same hazard already
        // guarded against for an out-of-range numeric string interval.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit must be a whole number');

        new RateLimitConfig(1.0e20, 60);
    }

    public function testConstructorRejectsANonFiniteFloatLimit(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit must be a whole number');

        new RateLimitConfig(NAN, 60);
    }

    public function testConstructorRejectsAFloatLimitExactlyAtTheIntBoundaryInsteadOfSilentlyWrappingItToIntMin(): void
    {
        // (float) PHP_INT_MAX itself rounds UP to exactly 2**63 (PHP_INT_MAX is odd,
        // so not exactly representable as a float) -- so a $limit of exactly that
        // value is not actually PHP_INT_MAX, and casting it to int wraps around to
        // PHP_INT_MIN instead (confirmed empirically: (int)(float)PHP_INT_MAX ===
        // PHP_INT_MIN). A boundary check using `>` instead of `>=` against
        // (float) PHP_INT_MAX would let exactly this value through uncaught.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit must be a whole number');

        new RateLimitConfig((float) PHP_INT_MAX, 60);
    }

    public function testConstructorRejectsAFloatIntervalExactlyAtTheIntBoundaryInsteadOfSilentlyWrappingItToIntMin(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a whole number of seconds');

        new RateLimitConfig(1, (float) PHP_INT_MAX);
    }

    public function testConstructorAcceptsAZeroPaddedNumericStringIntervalAsSeconds(): void
    {
        // is_numeric("060") is true, but filter_var("060", FILTER_VALIDATE_INT)
        // rejects any leading zero outright -- confirmed empirically -- which would
        // otherwise hard-fail a config sourced from a zero-padded duration field for
        // a value that unambiguously means 60 seconds.
        $config = new RateLimitConfig(1, '060');

        self::assertSame(60, $config->intervalSeconds);
    }

    public function testConstructorAcceptsASignedZeroPaddedNumericStringInterval(): void
    {
        $config = new RateLimitConfig(1, '+060');

        self::assertSame(60, $config->intervalSeconds);
    }

    public function testConstructorRejectsAZeroPaddedZeroNumericStringIntervalWithTheSamePositiveNumberMessage(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a positive number of seconds');

        new RateLimitConfig(1, '000');
    }

    public function testConstructorRejectsANegativeZeroPaddedNumericStringIntervalWithTheSamePositiveNumberMessage(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a positive number of seconds');

        new RateLimitConfig(1, '-060');
    }

    public function testConstructorAcceptsAZeroPaddedWholeNumberDecimalStringInterval(): void
    {
        $config = new RateLimitConfig(1, '060.0');

        self::assertSame(60, $config->intervalSeconds);
    }

    public function testConstructorRejectsAZeroExponentNotationStringIntervalAsNotPositive(): void
    {
        // "0e5" is zero, so it reaches the "positive" check -- never mangled by the
        // leading-zero handling into "e5".
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a positive number of seconds');

        new RateLimitConfig(1, '0e5');
    }

    public function testConstructorAcceptsExponentNotationStringsAsTheEquivalentNumber(): void
    {
        $config = new RateLimitConfig('1e3', ' 6E1 ', burst: '2.5e1');

        self::assertSame(1000, $config->limit);
        self::assertSame(60, $config->intervalSeconds);
        self::assertSame(25, $config->burst);
    }

    public static function invalidExponentStringProvider(): array
    {
        return [
            'fractional' => ['1.5e0'],
            'overflow' => ['1e400'],
            'out of int range' => ['1e19'],
        ];
    }

    #[DataProvider('invalidExponentStringProvider')]
    public function testConstructorRejectsAnExponentNotationStringThatIsNotAWholeIntRangeNumber(string $limit): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit must be a whole number');

        new RateLimitConfig($limit, 60);
    }

    public function testConstructorAcceptsANumericStringLimitAndBurstAsTheEquivalentInt(): void
    {
        // A config built from an external source (an env var, a JSON/YAML config
        // file, a database row) commonly carries $limit/$burst as a string just as
        // often as it carries $interval that way -- the same leniency already
        // granted there.
        $config = new RateLimitConfig('5', 60, burst: '2');

        self::assertSame(5, $config->limit);
        self::assertSame(2, $config->burst);
    }

    public function testConstructorRejectsANonNumericStringLimitWithAValidationExceptionNotARawTypeError(): void
    {
        // Before the fix, $limit was typed `int|float` only: a non-numeric string
        // argument cannot be weak-type-coerced to either, so PHP itself threw a raw,
        // uncaught TypeError here instead of this class's own ValidationException --
        // unlike every other malformed-input path in this file (including $interval,
        // which already accepted a string).
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit must be a whole number');

        new RateLimitConfig('5a', 60);
    }

    public function testConstructorRejectsANonNumericStringBurstWithAValidationExceptionNotARawTypeError(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit burst must be a whole number');

        new RateLimitConfig(5, 60, burst: '2a');
    }

    public function testConstructorRejectsAFractionalDecimalStringLimit(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit must be a whole number');

        new RateLimitConfig('5.5', 60);
    }

    public function testConstructorAcceptsAZeroPaddedNumericStringLimit(): void
    {
        $config = new RateLimitConfig('005', 60);

        self::assertSame(5, $config->limit);
    }

    public function testConstructorAcceptsATrailingDotDecimalStringIntervalWithNoFractionalDigits(): void
    {
        // "90." has no digits after its decimal point at all -- not just an
        // all-zero fraction like "90.0" -- but is just as unambiguously the whole
        // number 90: is_numeric("90.") is true, and rtrim('', '0') is '' the same
        // way rtrim('0', '0') is, so this was already accepted; this test and the
        // docblock update alongside it just make that explicit instead of leaving
        // it as an untested, undocumented side effect of the empty-fraction case.
        $config = new RateLimitConfig(1, '90.');

        self::assertSame(90, $config->intervalSeconds);
    }

    public function testConstructorAcceptsATrailingDotDecimalStringLimitWithNoFractionalDigits(): void
    {
        $config = new RateLimitConfig('5.', 60);

        self::assertSame(5, $config->limit);
    }

    public function testConstructorRejectsABareDotLimitWithAWholeNumberMessageNotTheMinimumOneBecauseItsNotNumeric(): void
    {
        // Before the fix, normalizeWholeNumber()'s string branch had no is_numeric()
        // gate (unlike normalizeInterval()'s own numeric-string path), so a bare "."
        // (is_numeric('.') is false) slipped into parseWholeNumberString() anyway:
        // its empty integral AND empty fraction both vacuously passed the
        // all-zero-fraction check, and the empty-integral fallback meant for a
        // genuinely all-zero case like ".0" silently rewrote it to "0" -- still
        // ultimately rejected by the "< 1" check, but via the wrong branch and a
        // misleading "must be at least 1" message instead of "must be a whole number".
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit must be a whole number');

        new RateLimitConfig('.', 60);
    }

    public function testConstructorRejectsABareDotBurstWithAWholeNumberMessageNotTheMinimumOneBecauseItsNotNumeric(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit burst must be a whole number');

        new RateLimitConfig(5, 60, burst: '.');
    }

    public function testConstructorRejectsABoolLimitInsteadOfSilentlyCoercingItToOneOrZero(): void
    {
        // Before the fix, $limit's plain int|float|string parameter type made PHP
        // itself silently coerce a bool argument to 1/0 (true/false), with no notice
        // at all -- confirmed empirically: new RateLimitConfig(true, 60) yielded
        // limit === 1. $limit is now widened to int|float|string|bool specifically so
        // a bool argument reaches this explicit rejection intact.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit must be a whole number');

        new RateLimitConfig(true, 60);
    }

    public function testConstructorRejectsABoolBurstInsteadOfSilentlyCoercingItToOneOrZero(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit burst must be a whole number');

        new RateLimitConfig(5, 60, burst: false);
    }

    public function testConstructorRejectsABoolIntervalInsteadOfSilentlyCoercingItToOneOrZero(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Rate limit interval must be a whole number of seconds');

        new RateLimitConfig(1, true);
    }
}
