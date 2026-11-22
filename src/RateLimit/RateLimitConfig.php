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
     * Constructor method.
     *
     * @param int $limit The number of calls allowed per window; must be at least 1.
     * @param int|string $interval The window's length: a positive number of seconds, or one
     *                              of "minute", "hour", "day".
     * @param RateLimitPolicy $policy The counting strategy the store should apply.
     * @param int|null $burst An optional allowance above $limit for a short burst, meaningful
     *                        only to a {@see RateLimitPolicy::TOKEN_BUCKET} store; must be at
     *                        least 1 when given.
     * @param RateLimitScope $scope What callers a single counter is shared across.
     *
     * @throws ValidationException If $limit or $burst is not a positive integer, or $interval
     *                              is neither a positive number of seconds nor a recognized
     *                              named window.
     */
    public function __construct(
        public int $limit,
        int|string $interval,
        public RateLimitPolicy $policy = RateLimitPolicy::FIXED_WINDOW,
        public ?int $burst = null,
        public RateLimitScope $scope = RateLimitScope::PER_TOOL_CLIENT
    ) {
        if ($this->limit < 1) {
            throw new ValidationException('Rate limit must be at least 1');
        }
        if ($this->burst !== null && $this->burst < 1) {
            throw new ValidationException('Rate limit burst must be at least 1');
        }

        $this->intervalSeconds = self::normalizeInterval($interval);
    }

    /**
     * A numeric string (e.g. "60") is accepted the same as the equivalent int, since
     * a config built from an external source (an env var, a JSON/YAML config file, a
     * database row) commonly carries every scalar as a string.
     *
     * @param int|string $interval The window's length to normalize.
     *
     * @return int The window's length in seconds.
     *
     * @throws ValidationException If $interval is neither a positive number of seconds nor
     *                              a recognized named window.
     */
    private static function normalizeInterval(int|string $interval): int
    {
        // is_numeric() is the gate deciding "this looks like a number, not a named
        // window" -- true for a signed int, a decimal ("60.5"), whitespace-padded
        // ("  60"), or an out-of-range value ("99999999999999999999") alike, so every
        // one of those gets a number-specific error below rather than falling through
        // to the "unrecognized named window" branch with a message that misleadingly
        // implies a word like "minute" was expected -- it is a number, just an
        // invalid one. filter_var(..., FILTER_VALIDATE_INT) is then the actual parse:
        // unlike a bare (int) cast, it returns false rather than silently truncating
        // a decimal or clamping an out-of-range value to PHP_INT_MAX.
        if (is_int($interval) || is_numeric($interval)) {
            $seconds = is_int($interval) ? $interval : filter_var($interval, FILTER_VALIDATE_INT);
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
}
