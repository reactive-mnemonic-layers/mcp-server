<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\RateLimit\RateLimitConfig;
use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;

/**
 * Interface for a tool that declares its own rate limit, dynamically, as
 * part of an MCP "tools/call" invocation. Checked by
 * {@see \Alcedo\Rml\McpServer\RateLimit\RateLimitGuard} ahead of a
 * {@see \Alcedo\Rml\McpServer\Attribute\RateLimit} attribute or the
 * server's default.
 */
interface ProvideRateLimit
{
    /**
     * @param RateLimitContext $context The call being considered.
     *
     * @return RateLimitConfig|null The limit to enforce for this call, or null to fall
     *                              back to the next entry in the precedence chain (the
     *                              tool's {@see \Alcedo\Rml\McpServer\Attribute\RateLimit}
     *                              attribute, then the server default, then unlimited).
     */
    public function getRateLimit(RateLimitContext $context): ?RateLimitConfig;
}
