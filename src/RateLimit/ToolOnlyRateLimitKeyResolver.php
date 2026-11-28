<?php

namespace Alcedo\Rml\McpServer\RateLimit;

use Alcedo\Rml\McpServer\Contract\RateLimitKeyResolver;

/**
 * The key resolver {@see RateLimitGuard} uses when an application does not
 * provide its own: a safe, inert fallback rather than a correctness trap.
 *
 * This package has no notion of caller identity (see {@see RateLimitContext}),
 * so every scope that would otherwise distinguish callers —
 * {@see RateLimitScope::PER_CLIENT}, `PER_TOOL_CLIENT`, and `PER_IDENTITY` —
 * collapses here to the same tool-only key as {@see RateLimitScope::PER_TOOL}.
 * In practice that means every caller of a given tool shares one counter: a
 * global-per-tool limit, not a per-caller one. An application that needs
 * callers distinguished (almost always true once more than one client uses
 * the server) must provide its own {@see RateLimitKeyResolver}, sourcing
 * identity from wherever it is authenticated.
 *
 * A key names ONE counter, whatever config it is consumed under: every
 * {@see RateLimitScope::GLOBAL} config shares the single `'global'` counter
 * (that is what GLOBAL means: one server-wide budget), and every tool-scoped
 * config for a tool shares `'tool:<name>'` -- including a {@see
 * \Alcedo\Rml\McpServer\Contract\ProvideRateLimit} tool returning different
 * configs per call (deliberately, so tightening the limit under load keeps the
 * calls already counted) and the server default applied while a registered
 * tool fails to resolve. Use GLOBAL for one server-wide config (typically the
 * server default), not as a per-tool limit; an application that needs
 * per-config counters provides its own {@see RateLimitKeyResolver}.
 */
final class ToolOnlyRateLimitKeyResolver implements RateLimitKeyResolver
{
    /**
     * @param RateLimitContext $context The call being keyed. When {@see
     *                                   RateLimitContext::$toolExists} is false,
     *                                   `$context->toolName` is unverified,
     *                                   attacker-controlled input and is never used
     *                                   here to build the key — see {@see
     *                                   RateLimitContext::forUnknownTool()} for why.
     * @param RateLimitScope $scope What the resulting key should be shared across; ignored
     *                              beyond distinguishing {@see RateLimitScope::GLOBAL} from
     *                              every tool-scoped value, since this resolver cannot tell
     *                              callers apart.
     *
     * @return string The storage key to count $context's call against.
     */
    public function resolve(RateLimitContext $context, RateLimitScope $scope): string
    {
        // Checked ahead of $context->toolExists deliberately: a GLOBAL scope's whole
        // point is one shared counter for everything, probes against a nonexistent
        // tool included -- checking toolExists first (as an earlier version of this
        // method did) routed every such probe to a separate RateLimitContext::UNKNOWN_TOOL_SENTINEL
        // bucket instead, letting an attacker who had exhausted the real 'global' bucket
        // keep going under that second, independent budget, roughly doubling the
        // throughput a GLOBAL scope was configured to cap. This is not the same as
        // keying BY the unverified tool name (still never done, for any scope): a
        // fixed 'global' string does not vary with $context->toolName any more than
        // the sentinel below does.
        if ($scope === RateLimitScope::GLOBAL) {
            return 'global';
        }

        if (!$context->toolExists) {
            return RateLimitContext::UNKNOWN_TOOL_SENTINEL;
        }

        return 'tool:' . $context->toolName;
    }
}
