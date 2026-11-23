<?php

namespace Alcedo\Rml\McpServer\RateLimit;

use Alcedo\Rml\McpServer\Exception\ValidationException;

/**
 * Describes a rate limit to enforce for a "tools/call" invocation: how
 * many calls are allowed, over what window, under which counting
 * {@see RateLimitPolicy}, and what callers a single counter is shared
 * across (its {@see RateLimitScope}).
 *
 * A value object only — this package neither counts nor stores anything;
 * a downstream {@see \Alcedo\Rml\McpServer\Contract\RateLimiterStore}
 * interprets this configuration against its own counters.
 */
final readonly class RateLimitConfig
{
    /**
     * @var int The window's length, normalized to seconds.
     */
    public int $intervalSeconds;

    /**
     * @var int The number of calls allowed per window, normalized from $limit.
     */
    public int $limit;

    /**
     * @var int|null An optional allowance above $limit for a short burst, normalized from $burst.
     */
    public ?int $burst;

    /**
     * Constructor method.
     *
     * @param int|float $limit The number of calls allowed per window: a whole-number float
     *                          (e.g. `5.0`) is accepted the same as the equivalent int; a
     *                          fractional one (e.g. `5.9`) is rejected -- see
     *                          {@see self::normalizeWholeNumber()} for why `float` is accepted
     *                          here at all, rather than only `int`. Must be at least 1.
     * @param int|float|string $interval The window's length: a positive number of seconds
     *                              (a whole-number float, e.g. `90.0`, or an equivalent
     *                              numeric string, e.g. `"90"` or `"90.0"`, is accepted the
     *                              same as the equivalent int; a fractional one, e.g. `90.5`
     *                              or `"90.5"`, is rejected -- see {@see self::normalizeInterval()}
     *                              for why `float` is accepted here at all, rather than only
     *                              `int|string`), or one of "minute", "hour", "day".
     * @param RateLimitPolicy $policy The counting strategy the store should apply.
     * @param int|float|null $burst An optional allowance above $limit for a short burst,
     *                        meaningful only to a {@see RateLimitPolicy::TOKEN_BUCKET} store;
     *                        the same whole-number-float leniency as $limit applies. Must be
     *                        at least 1 when given.
     * @param RateLimitScope $scope What callers a single counter is shared across.
     *
     * @throws ValidationException If $limit or $burst is not a positive whole number, or
     *                              $interval is neither a positive number of seconds nor a
     *                              recognized named window.
     */
    public function __construct(
        int|float $limit,
        int|float|string $interval,
        public RateLimitPolicy $policy = RateLimitPolicy::FIXED_WINDOW,
        int|float|null $burst = null,
        public RateLimitScope $scope = RateLimitScope::PER_TOOL_CLIENT
    ) {
        $this->limit = self::normalizeWholeNumber($limit, 'Rate limit');
        if ($this->limit < 1) {
            throw new ValidationException('Rate limit must be at least 1');
        }

        $this->burst = $burst !== null ? self::normalizeWholeNumber($burst, 'Rate limit burst') : null;
        if ($this->burst !== null && $this->burst < 1) {
            throw new ValidationException('Rate limit burst must be at least 1');
        }

        $this->intervalSeconds = self::normalizeInterval($interval);
    }

    /**
     * Normalizes a whole-number float (e.g. `5.0`) down to the equivalent int, the same
     * leniency {@see self::normalizeInterval()} already grants $interval -- a config built
     * from a JSON/YAML number literal commonly carries even a small, deliberately-whole
     * count like a call limit as a float. A plain `int|float` parameter type (as on $limit
     * and $burst above) would otherwise let PHP's own weak-typing coercion silently
     * truncate a genuinely fractional float (e.g. `5.9` becomes `5`, with only a
     * deprecation notice, not an exception) before this method ever saw it -- the exact
     * bug this method exists to close, by being the thing that type is widened to reach.
     *
     * A bare `(int)` cast is deliberately avoided for the bounds check: cast directly, an
     * out-of-range float (e.g. `1.0e20`) silently produces a nonsense, wrapped-around int
     * rather than failing -- the same hazard {@see self::normalizeInterval()} already
     * guards against for an out-of-range numeric string via `filter_var(...,
     * FILTER_VALIDATE_INT)`, which has no float-input mode of its own, so this method
     * checks the range explicitly instead.
     *
     * The upper bound is checked with `>=`, not `>`, against `(float) PHP_INT_MAX`
     * specifically because that cast itself already rounds UP past the true, odd
     * (non-power-of-two) `PHP_INT_MAX`, to exactly `2**63` -- so a `$value` of exactly
     * `(float) PHP_INT_MAX` is not actually representable as `PHP_INT_MAX` at all, and
     * `(int) $value` on it wraps around to `PHP_INT_MIN` (confirmed empirically: `(int)
     * (float) PHP_INT_MAX === PHP_INT_MIN`) -- i.e. a bare `>` here would let through
     * the exact nonsense-wraparound case this method exists to reject. The lower bound
     * needs no equivalent adjustment: `PHP_INT_MIN` is a power of two, so `(float)
     * PHP_INT_MIN` is exact, and casting it back to `int` is safe.
     *
     * @param int|float $value The value to normalize.
     * @param string $label The value's name, used to build the exception message.
     *
     * @return int The normalized whole number.
     *
     * @throws ValidationException If $value is a float that is not a whole number, or is
     *                              outside the range an int can represent.
     */
    private static function normalizeWholeNumber(int|float $value, string $label): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (!is_finite($value) || $value !== floor($value) || $value < (float) PHP_INT_MIN || $value >= (float) PHP_INT_MAX) {
            throw new ValidationException(sprintf('%s must be a whole number', $label));
        }

        return (int) $value;
    }

    /**
     * A numeric string (e.g. "60") is accepted the same as the equivalent int, since
     * a config built from an external source (an env var, a JSON/YAML config file, a
     * database row) commonly carries every scalar as a string. A float (e.g. from a
     * JSON/YAML number literal) is accepted the same way -- but only when it is a
     * whole number: PHP's own `int|string` parameter-type coercion would otherwise
     * silently truncate a fractional float (e.g. `90.5` becomes `90`, with only a
     * deprecation notice, not an exception) before this method ever saw it, so the
     * parameter type here (and on the constructor) is widened to `int|float|string`
     * specifically so a fractional float reaches is_numeric()/filter_var() below
     * and is rejected, rather than being silently rounded away by the engine. A
     * decimal numeric string whose fractional part is all zeros (e.g. "90.0") is
     * just as much a whole number as the float `90.0` already accepted this way,
     * so {@see self::parseWholeSeconds()} strips that trailing ".0" before handing
     * the rest to `filter_var()`, rather than leaving the two "equivalent" input
     * forms inconsistently accepted.
     *
     * @param int|float|string $interval The window's length to normalize.
     *
     * @return int The window's length in seconds.
     *
     * @throws ValidationException If $interval is neither a positive number of seconds nor
     *                              a recognized named window.
     */
    private static function normalizeInterval(int|float|string $interval): int
    {
        // is_numeric() is the gate deciding "this looks like a number, not a named
        // window" -- true for an int or float value, a decimal string ("60.5"),
        // whitespace-padded ("  60"), or an out-of-range value ("99999999999999999999")
        // alike, so every one of those gets a number-specific error below rather than
        // falling through to the "unrecognized named window" branch with a message
        // that misleadingly implies a word like "minute" was expected -- it is a
        // number, just an invalid one. (No separate is_int() check is needed alongside
        // it: is_numeric() already returns true for every int, so it alone is the
        // complete gate.)
        if (is_numeric($interval)) {
            $seconds = self::parseWholeSeconds($interval);
            if ($seconds === false) {
                throw new ValidationException('Rate limit interval must be a whole number of seconds');
            }
            if ($seconds < 1) {
                throw new ValidationException('Rate limit interval must be a positive number of seconds');
            }

            return $seconds;
        }

        return match ($interval) {
            'minute' => 60,
            'hour' => 3600,
            'day' => 86400,
            default => throw new ValidationException(sprintf('Unrecognized rate limit interval "%s"', $interval)),
        };
    }

    /**
     * Parses an already-confirmed-numeric $interval (an int, a float, or a numeric
     * string) down to a whole number of seconds, or false when it is not one.
     *
     * `filter_var(..., FILTER_VALIDATE_INT)` is the actual parse for a string or an
     * int: unlike a bare `(int)` cast, it returns false rather than silently
     * truncating a decimal or clamping an out-of-range value to PHP_INT_MAX -- but it
     * has no float-input mode of its own and rejects any string containing a decimal
     * point outright, regardless of what follows it, so both are handled ahead of it
     * here: a float is delegated to {@see self::normalizeWholeNumber()} -- the exact
     * same range- and whole-number-check $limit/$burst already go through, rather
     * than a second, independent copy of it that could drift out of sync with a
     * future fix to that check (as happened once already: an earlier version of this
     * method's own, separate float check shared normalizeWholeNumber()'s now-fixed
     * off-by-one at the `PHP_INT_MAX` boundary) -- and a decimal string's fractional
     * part is checked and, when it really is all zeros (e.g. "90.0"), stripped --
     * leaving the integral part to still go through the same `filter_var()` call, so
     * its existing out-of-range protection is never bypassed. A string using
     * scientific notation (e.g. "9e1") is left alone and handed to `filter_var()`
     * as-is, matching this method's pre-existing behavior for it (rejected, since
     * `FILTER_VALIDATE_INT` has never accepted that notation) -- this method only
     * closes the specific "equivalent whole-number decimal form" gap raised against
     * it, not every notation `is_numeric()` happens to accept.
     *
     * @param int|float|string $interval A value already confirmed by the caller to be
     *                                    either an int or `is_numeric()`.
     *
     * @return int|false The whole number of seconds, or false when $interval is not one.
     */
    private static function parseWholeSeconds(int|float|string $interval): int|false
    {
        if (is_int($interval)) {
            return $interval;
        }

        if (is_float($interval)) {
            try {
                return self::normalizeWholeNumber($interval, 'Rate limit interval');
            } catch (ValidationException) {
                // Reported as "must be a whole number of seconds" by the caller
                // instead -- this method only ever signals "not a whole number" via
                // its `false` return, never its own ValidationException, so the
                // caller's single error message for that case stays the source of
                // truth regardless of which branch here produced the rejection.
                return false;
            }
        }

        $trimmed = trim($interval);
        if (str_contains($trimmed, '.') && !str_contains($trimmed, 'e') && !str_contains($trimmed, 'E')) {
            [$integral, $fraction] = array_pad(explode('.', $trimmed, 2), 2, '');
            if (rtrim($fraction, '0') !== '') {
                return false;
            }

            $trimmed = in_array($integral, ['', '+', '-'], true) ? '0' : $integral;
        }

        // A zero-padded, plain (no decimal point, no exponent) digit string -- e.g.
        // "060" -- is just as unambiguous a whole number as "60", and is_numeric()
        // already accepts it, but filter_var(..., FILTER_VALIDATE_INT) rejects ANY
        // leading zero outright (confirmed empirically: filter_var("060", ...) is
        // false while filter_var("60", ...) is int(60)), so that leading padding is
        // stripped here first -- guarded by the regex so this never touches a string
        // using exponent notation (e.g. "0e5"), which is_numeric() also accepts but
        // this method has never supported and a blind ltrim() on could mangle (e.g.
        // into "e5") rather than leaving it to be rejected by filter_var() as before.
        if (preg_match('/^[+-]?[0-9]+$/', $trimmed) === 1) {
            $trimmed = self::stripLeadingZeros($trimmed);
        }

        return filter_var($trimmed, FILTER_VALIDATE_INT);
    }

    /**
     * Strips redundant leading zeros from a plain (optionally signed) digit string,
     * collapsing an all-zero digit string (e.g. "-000") down to "0" rather than a
     * bare sign with nothing after it (e.g. "-"), which `filter_var()` would reject.
     *
     * @param string $digits A string matching `/^[+-]?[0-9]+$/`.
     *
     * @return string The equivalent digit string with no leading zeros.
     */
    private static function stripLeadingZeros(string $digits): string
    {
        $sign = '';
        if ($digits[0] === '+' || $digits[0] === '-') {
            $sign = $digits[0];
            $digits = substr($digits, 1);
        }

        $digits = ltrim($digits, '0');

        return $digits === '' ? '0' : $sign . $digits;
    }
}
