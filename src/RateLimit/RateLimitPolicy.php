<?php

namespace Alcedo\Rml\McpServer\RateLimit;

/**
 * The counting strategy a {@see RateLimitConfig} asks the downstream
 * {@see \Alcedo\Rml\McpServer\Contract\RateLimiterStore} to enforce. The
 * strategy itself is implemented by the store (e.g. a Symfony
 * `symfony/rate-limiter` bridge); this package only carries the choice.
 */
enum RateLimitPolicy: string
{
    case FIXED_WINDOW = 'fixed_window';
    case SLIDING_WINDOW = 'sliding_window';
    case TOKEN_BUCKET = 'token_bucket';
}
