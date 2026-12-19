<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\RateLimit\RateLimitConfig;
use Alcedo\Rml\McpServer\RateLimit\RateLimitStatus;

/**
 * The persistence gap this package deliberately leaves open: counting
 * actual calls against a {@see RateLimitConfig} under a given key. This
 * package contains no concrete data persister — implemented downstream
 * (e.g. a `symfony/rate-limiter` bridge backed by Redis or a cache pool).
 *
 * An implementation must be atomic under concurrent callers for the same
 * key (e.g. a Redis `INCR`, or a lock around the counter); that guarantee
 * is entirely the implementer's responsibility, not something this
 * package can enforce.
 *
 * Enforcement fails CLOSED: any exception thrown from {@see self::consume()}
 * rejects the call with an `INTERNAL_ERROR` before the tool runs, so an outage
 * of the backing store blocks every rate-limited `tools/call` until it
 * recovers. (The one exception is a call to a tool that failed to resolve: it
 * is rejected either way, so it reports the resolution failure -- e.g.
 * METHOD_NOT_FOUND -- instead of the store's; only a RATE_LIMITED denial
 * replaces that.) An implementation that prefers to fail open should catch
 * its own backend failures and return an allowing {@see RateLimitStatus}
 * instead.
 */
interface RateLimiterStore
{
    /**
     * Consumes $tokens against the counter for $key, as configured by $config,
     * and reports whether the call is still within the limit.
     *
     * @param string $key The storage key identifying the counter, as built by a
     *                    {@see RateLimitKeyResolver}.
     * @param RateLimitConfig $config The limit being enforced.
     * @param int $tokens How many units of the limit this call consumes.
     *
     * @return RateLimitStatus
     */
    public function consume(string $key, RateLimitConfig $config, int $tokens = 1): RateLimitStatus;

    /**
     * Reports the current state of the counter for $key without consuming
     * against it.
     *
     * @param string $key The storage key identifying the counter, as built by a
     *                    {@see RateLimitKeyResolver}.
     * @param RateLimitConfig $config The limit being enforced.
     *
     * @return RateLimitStatus
     */
    public function peek(string $key, RateLimitConfig $config): RateLimitStatus;
}
