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
 * An implementation MUST NOT key or scope by `$context->toolName`,
 * `$context->arguments`, OR `$context->meta` when {@see RateLimitContext::$toolExists}
 * is false — see {@see RateLimitContext::forUnknownTool()}. All three are
 * unverified, attacker-controlled input for a tool that does not exist (yes,
 * `$context->meta` too: it is the request's raw `_meta` bag, exactly as
 * client-supplied as the tool name and arguments it travels alongside);
 * keying by any of them would let an attacker manufacture an unlimited
 * number of fresh, individually-unthrottled counters simply by varying that
 * one field on every probe, defeating the one protection a server default is
 * meant to provide against exactly that kind of probing.
 * {@see RateLimitContext::argumentsHash()} already protects itself against
 * this (it ignores the actual arguments and returns a fixed value whenever
 * `$toolExists` is false); an implementation that reads `$context->arguments`
 * or `$context->meta` directly instead must apply the same restriction itself
 * — neither property can protect itself the way the `argumentsHash()` method
 * can, since both are plain, readable fields.
 *
 * The key names a counter, not a config: {@see RateLimiterStore::consume()}
 * receives the config alongside the key on every call, and calls consumed
 * under different configs but the same key share one counter. An
 * implementation that wants separate budgets per config must put that
 * distinction into the key itself.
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
