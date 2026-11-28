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
     * @param int|float|string|bool $limit The number of calls allowed per window: a
     *                          whole-number float or numeric string (e.g. `5.0` or `"5"`) is
     *                          accepted the same as the equivalent int, since a config built
     *                          from an external source (an env var, a JSON/YAML config file,
     *                          a database row) commonly carries this the same way it carries
     *                          $interval; a fractional or otherwise non-whole-number value
     *                          (e.g. `5.9`, `"5a"`, a `bool` -- see {@see
     *                          self::normalizeWholeNumber()} for why `bool` is accepted here
     *                          at all, rather than only `int|float|string`) is rejected. Must
     *                          be at least 1.
     * @param int|float|string|bool $interval The window's length: a positive number of
     *                              seconds (a whole-number float, e.g. `90.0`, or an
     *                              equivalent numeric string, e.g. `"90"` or `"90.0"`, is
     *                              accepted the same as the equivalent int; a fractional one,
     *                              e.g. `90.5` or `"90.5"`, or a `bool`, is rejected -- see
     *                              {@see self::normalizeInterval()} for why `float`/`bool` are
     *                              accepted here at all, rather than only `int|string`), or
     *                              one of "minute", "hour", "day".
     * @param RateLimitPolicy $policy The counting strategy the store should apply.
     * @param int|float|string|bool|null $burst An optional allowance above $limit for a short
     *                        burst, meaningful only to a {@see RateLimitPolicy::TOKEN_BUCKET}
     *                        store; the same leniency (and rejections) as $limit apply. Must
     *                        be at least 1 when given.
     * @param RateLimitScope $scope What callers a single counter is shared across.
     *
     * @throws ValidationException If $limit or $burst is not a positive whole number, or
     *                              $interval is neither a positive number of seconds nor a
     *                              recognized named window.
     */
    public function __construct(
        int|float|string|bool $limit,
        int|float|string|bool $interval,
        public RateLimitPolicy $policy = RateLimitPolicy::FIXED_WINDOW,
        int|float|string|bool|null $burst = null,
        public RateLimitScope $scope = RateLimitScope::PER_TOOL_CLIENT
    ) {
        $this->limit = self::normalizePositiveWholeNumber($limit, 'Rate limit');
        $this->burst = $burst !== null ? self::normalizePositiveWholeNumber($burst, 'Rate limit burst') : null;

        $this->intervalSeconds = self::normalizeInterval($interval);
    }

    /**
     * Normalizes a whole-number float (e.g. `5.0`) or numeric string (e.g. `"5"`) down to
     * the equivalent int, the same leniency {@see self::normalizeInterval()} already grants
     * $interval -- a config built from an external source (an env var, a JSON/YAML config
     * file, a database row) commonly carries even a small, deliberately-whole count like a
     * call limit as a float or a string just as often as it carries $interval that way. A
     * plain `int` parameter type would otherwise either let PHP's own weak-typing coercion
     * silently truncate a genuinely fractional float (e.g. `5.9` becomes `5`, with only a
     * deprecation notice, not an exception) before this method ever saw it, or -- for a
     * non-numeric string (e.g. `"5a"`), which weak-typing cannot coerce at all -- let a raw,
     * uncaught `TypeError` escape instead of this class's own `ValidationException`, the way
     * every other malformed-input path in this file reports one.
     *
     * A bare `(int)` cast is deliberately avoided for the float bounds check: cast directly, an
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
     * PHP_INT_MIN` is exact, and casting it back to `int` is safe. A numeric string goes
     * through {@see self::parseWholeNumberString()} instead, which already applies the
     * equivalent out-of-range protection for a string via `filter_var()`.
     *
     * A `bool` is rejected explicitly, rather than left to PHP's own weak-typing
     * coercion: against a plain `int` (or `int|float|string`) parameter type, PHP
     * coerces `true`/`false` to `1`/`0` silently, with no notice at all -- confirmed
     * empirically that `new RateLimitConfig(true, 60)` yielded `limit === 1` before
     * this method's parameter type (and the constructor's) was widened to include
     * `bool` specifically so a `bool` argument reaches this method intact, the exact
     * same technique already used for a fractional float.
     *
     * @param int|float|string|bool $value The value to normalize.
     * @param string $label The value's name, used to build the exception message.
     *
     * @return int The normalized whole number.
     *
     * @throws ValidationException If $value is not a whole number, or is outside the range
     *                              an int can represent.
     */
    private static function normalizeWholeNumber(int|float|string|bool $value, string $label): int
    {
        if (is_bool($value)) {
            throw new ValidationException(sprintf('%s must be a whole number', $label));
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            // Gated by is_numeric() first, the same way normalizeInterval() already
            // gates its own numeric-string path before ever reaching
            // parseWholeNumberString() -- that method's own lexical parsing has no
            // such gate (it is also reached, via parseWholeSeconds(), from a caller
            // that already applied it), so without this, a bare "." (not numeric:
            // is_numeric('.') is false) slipped through undetected: its empty
            // integral AND empty fraction both vacuously pass the "is this an
            // all-zero/empty fraction" check, and the empty-integral fallback meant
            // for a genuinely all-zero case like ".0" or "+.0" silently rewrote it to
            // "0" instead -- still ultimately rejected by the "< 1" check below, but
            // via the wrong branch and a misleading "must be at least 1" message.
            if (!is_numeric($value)) {
                throw new ValidationException(sprintf('%s must be a whole number', $label));
            }

            $parsed = self::parseWholeNumberString($value);
            if ($parsed === false) {
                throw new ValidationException(sprintf('%s must be a whole number', $label));
            }

            return $parsed;
        }

        if (!is_finite($value) || $value !== floor($value) || $value < (float) PHP_INT_MIN || $value >= (float) PHP_INT_MAX) {
            throw new ValidationException(sprintf('%s must be a whole number', $label));
        }

        return (int) $value;
    }

    /**
     * {@see self::normalizeWholeNumber()}, plus the "at least 1" check $limit and
     * $burst each need -- extracted since the two were previously an identical,
     * independently-repeated two-line "normalize, then throw if below the minimum"
     * block differing only in $label, which a future change to either part (the
     * whole-number check, or the minimum itself) would otherwise have to apply
     * twice and could let drift out of sync.
     *
     * @param int|float|string|bool $value The value to normalize.
     * @param string $label The value's name, used to build the exception message.
     *
     * @return int The normalized whole number, guaranteed to be at least 1.
     *
     * @throws ValidationException If $value is not a whole number, is outside the
     *                              range an int can represent, or is below 1.
     */
    private static function normalizePositiveWholeNumber(int|float|string|bool $value, string $label): int
    {
        $normalized = self::normalizeWholeNumber($value, $label);
        if ($normalized < 1) {
            throw new ValidationException(sprintf('%s must be at least 1', $label));
        }

        return $normalized;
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
     * @param int|float|string|bool $interval The window's length to normalize.
     *
     * @return int The window's length in seconds.
     *
     * @throws ValidationException If $interval is neither a positive number of seconds nor
     *                              a recognized named window.
     */
    private static function normalizeInterval(int|float|string|bool $interval): int
    {
        // Rejected explicitly, ahead of is_numeric() (which is already false for a
        // bool, so this would otherwise fall through to the "unrecognized named
        // window" branch below with a confusing message -- sprintf('%s', true)
        // renders as "1", easily mistaken for a real numeric value rather than a
        // bool): PHP's own weak-typing coercion against a plain `int` (or
        // `int|float|string`) parameter type would otherwise silently coerce
        // `true`/`false` to `1`/`0` before this method ever saw it, the same class of
        // bug already fixed here for a fractional float -- confirmed empirically
        // that `new RateLimitConfig(1, true)` yielded `intervalSeconds === 1` before
        // this method's parameter type (and the constructor's) was widened to
        // include `bool` specifically so a `bool` argument reaches this check intact.
        if (is_bool($interval)) {
            throw new ValidationException('Rate limit interval must be a whole number of seconds');
        }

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

        // Case- and padding-insensitive, matching the leniency already given to a
        // whitespace-padded numeric string above (e.g. "Minute" from an env file).
        return match (strtolower(trim($interval))) {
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
     * scientific notation (e.g. "9e1") is parsed by {@see self::parseWholeNumberString()}
     * exactly as the equivalent float would be.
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

        return self::parseWholeNumberString($interval);
    }

    /**
     * Parses a numeric string down to a whole number, or false when it is not one --
     * the single, shared leaf-level string parser behind both {@see self::parseWholeSeconds()}
     * (for $interval) and {@see self::normalizeWholeNumber()} (for $limit/$burst), so a
     * future fix to how a string is parsed (as already happened twice: the all-zero
     * decimal fraction case, then the leading-zero case) only ever needs applying once.
     *
     * `filter_var(..., FILTER_VALIDATE_INT)` is the actual parse: unlike a bare `(int)`
     * cast, it returns false rather than silently truncating a decimal or clamping an
     * out-of-range value to PHP_INT_MAX -- but it rejects any string containing a decimal
     * point outright, regardless of what follows it, and rejects any leading zero
     * outright too, so both are handled ahead of it here: a decimal string's fractional
     * part is checked and, when it really is all zeros (e.g. "90.0") -- including no
     * fractional digits at all (e.g. "90.", equally unambiguous as a whole number) --
     * stripped, and a plain (no decimal point, no exponent) digit string's leading
     * zeros (e.g. "060") are stripped -- in both cases leaving the result to still go
     * through the same `filter_var()` call, so its existing out-of-range protection is
     * never bypassed. A
     * numeric string using scientific notation (e.g. "1e3"), which `filter_var()`
     * rejects outright, is instead converted to a float and held to the very same
     * whole-number and int-range checks a float argument gets -- so "1e3" is accepted
     * exactly as `1e3` is, as the public docblocks promise for any numeric string.
     *
     * @param string $value A numeric string to parse (the caller confirms `is_numeric()`
     *                       first where that matters -- see {@see self::normalizeInterval()} --
     *                       but this method rejects a non-numeric string just as safely
     *                       on its own, via `filter_var()`'s own strictness).
     *
     * @return int|false The whole number, or false when $value is not one.
     */
    private static function parseWholeNumberString(string $value): int|false
    {
        $trimmed = trim($value);
        if (is_numeric($trimmed) && stripos($trimmed, 'e') !== false) {
            $float = (float) $trimmed;
            if (!is_finite($float) || $float !== floor($float) || $float < (float) PHP_INT_MIN || $float >= (float) PHP_INT_MAX) {
                return false;
            }

            return (int) $float;
        }

        if (str_contains($trimmed, '.')) {
            [$integral, $fraction] = array_pad(explode('.', $trimmed, 2), 2, '');
            if (rtrim($fraction, '0') !== '') {
                return false;
            }

            $trimmed = in_array($integral, ['', '+', '-'], true) ? '0' : $integral;
        }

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
