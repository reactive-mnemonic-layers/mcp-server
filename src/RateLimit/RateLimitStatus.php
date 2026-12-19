<?php

namespace Alcedo\Rml\McpServer\RateLimit;

/**
 * The outcome of consulting a {@see \Alcedo\Rml\McpServer\Contract\RateLimiterStore}
 * (or a {@see \Alcedo\Rml\McpServer\Contract\SelfRateLimited} tool) for a given
 * call: whether it is allowed, and the bookkeeping a caller needs either to
 * report a denial or to surface the remaining allowance.
 */
final readonly class RateLimitStatus
{
    /**
     * Constructor method.
     *
     * @param bool $allowed Whether the call is allowed to proceed.
     * @param int $remaining The number of calls remaining in the current window.
     * @param int $limit The configured limit the counter is enforcing.
     * @param int $retryAfterSeconds How long the caller should wait before retrying;
     *                                meaningful only when $allowed is false.
     * @param int $resetAt The unix timestamp at which the current window resets.
     */
    public function __construct(
        public bool $allowed,
        public int $remaining,
        public int $limit,
        public int $retryAfterSeconds = 0,
        public int $resetAt = 0
    ) {
        // ...
    }
}
