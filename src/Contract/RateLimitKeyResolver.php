<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;
use Alcedo\Rml\McpServer\RateLimit\RateLimitScope;

/**
 * Turns a {@see RateLimitContext} and a {@see RateLimitScope} into the
 * storage key a {@see RateLimiterStore} counts against.
 *
 * This package ships {@see \Alcedo\Rml\McpServer\RateLimit\ToolOnlyRateLimitKeyResolver},
 * a tool-only fallback, since it has no notion of caller identity. An
 * application that needs {@see RateLimitScope::PER_CLIENT}, `PER_TOOL_CLIENT`,
 * or `PER_IDENTITY` to actually distinguish callers must provide its own
 * implementation, sourcing identity from wherever it is authenticated
 * (a session, an API token, the request).
 *
 * An implementation MUST NOT key or scope by `$context->toolName` when {@see
 * RateLimitContext::$toolExists} is false — see {@see RateLimitContext::forUnknownTool()}.
 * That name is unverified, attacker-controlled input for a tool that does not
 * exist; keying by it would let an attacker manufacture an unlimited number of
 * fresh, individually-unthrottled counters simply by varying the name on every
 * probe, defeating the one protection a server default is meant to provide
 * against exactly that kind of probing.
 */
interface RateLimitKeyResolver
{
    /**
     * @param RateLimitContext $context The call being keyed.
     * @param RateLimitScope $scope What the resulting key should be shared across.
     *
     * @return string The storage key to count $context's call against.
     */
    public function resolve(RateLimitContext $context, RateLimitScope $scope): string;
}
