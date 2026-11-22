<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;
use Alcedo\Rml\McpServer\RateLimit\RateLimitStatus;

/**
 * Interface for a tool that owns its own rate-limiting decision entirely —
 * per-user quotas, time-of-day windows, an external budget service,
 * whatever its creator chooses — rather than delegating to this package's
 * {@see \Alcedo\Rml\McpServer\Contract\RateLimiterStore}/
 * {@see \Alcedo\Rml\McpServer\RateLimit\RateLimitConfig} precedence chain.
 *
 * Checked first by {@see \Alcedo\Rml\McpServer\RateLimit\RateLimitGuard};
 * when a tool implements this, nothing else in the precedence chain
 * (`ProvideRateLimit`, the `#[RateLimit]` attribute, the server default)
 * is consulted. The server only asks "may I run?" and obeys the returned
 * status — including consuming (e.g. incrementing its own counter) after
 * the tool has run, if that is how the tool wants to account for it.
 */
interface SelfRateLimited
{
    /**
     * @param RateLimitContext $context The call being considered.
     *
     * @return RateLimitStatus Whether the call is allowed to proceed.
     */
    public function checkRateLimit(RateLimitContext $context): RateLimitStatus;
}
