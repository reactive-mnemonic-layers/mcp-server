<?php

namespace Alcedo\Rml\McpServer\RateLimit;

use Alcedo\Rml\McpServer\RateLimit\RateLimitConfig;
use Alcedo\Rml\McpServer\RateLimit\RateLimitPolicy;
use Alcedo\Rml\McpServer\RateLimit\RateLimitScope;
use Attribute;

/**
 * Declares a static rate limit for a tool class, read by
 * {@see \Alcedo\Rml\McpServer\RateLimit\RateLimitGuard} when the tool
 * implements neither {@see \Alcedo\Rml\McpServer\Contract\SelfRateLimited}
 * nor {@see \Alcedo\Rml\McpServer\Contract\ProvideRateLimit}.
 *
 * Deliberately not repeatable, and not bound to a particular method: it
 * applies uniformly to every tool resolved from the class it decorates.
 * A class that backs several tools (e.g. one per public method, each
 * resolved by the container as an `[$object, 'method']` pair) whose
 * limits differ from one another should implement {@see
 * \Alcedo\Rml\McpServer\Contract\ProvideRateLimit} instead and branch
 * on the call's tool name, rather than this attribute gaining a second,
 * method-scoped identity.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class RateLimit
{
    /**
     * @var RateLimitConfig The limit this attribute declares.
     */
    public RateLimitConfig $config;

    /**
     * Constructor method.
     *
     * @param int|float|string|bool $limit The number of calls allowed per window: a
     *                          whole-number float or numeric string is accepted the same
     *                          as the equivalent int; a fractional or otherwise
     *                          non-whole-number value (including a `bool`) is rejected.
     *                          Must be at least 1.
     * @param int|float|string|bool $interval The window's length: a positive number of
     *                              seconds (a whole-number float, e.g. `90.0`, or an
     *                              equivalent numeric string, e.g. `"90.0"`, is accepted the
     *                              same as the equivalent int; a fractional one, or a
     *                              `bool`, is rejected), or one of "minute", "hour", "day".
     * @param RateLimitPolicy $policy The counting strategy the store should apply.
     * @param int|float|string|bool|null $burst An optional allowance above $limit for a
     *                        short burst; the same leniency (and rejections) as $limit apply.
     * @param RateLimitScope $scope What callers a single counter is shared across.
     */
    public function __construct(
        int|float|string|bool $limit,
        int|float|string|bool $interval,
        RateLimitPolicy $policy = RateLimitPolicy::FIXED_WINDOW,
        int|float|string|bool|null $burst = null,
        RateLimitScope $scope = RateLimitScope::PER_TOOL_CLIENT
    ) {
        $this->config = new RateLimitConfig($limit, $interval, $policy, $burst, $scope);
    }
}
