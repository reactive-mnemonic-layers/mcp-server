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
 * status.
 *
 * {@see self::checkRateLimit()} is called exactly once per call, strictly
 * before the tool executes — never again afterward; there is no
 * post-execution hook calling back into the tool, from this interface or
 * anywhere else in this package. A tool that wants to account for a call
 * only once it has actually finished running (e.g. consuming its own
 * counter after success, rather than before attempting the work) must do
 * that bookkeeping itself, from within its own invocation logic, entirely
 * on its own — not by relying on the framework to call back into it.
 *
 * A tool that is also a {@see RequireProgress} must then count in an object or store that it
 * refers to, not in a property of its own: every run gets a copy of the tool, so a counter raised
 * while it runs would be lost, and the limit never reached.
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
