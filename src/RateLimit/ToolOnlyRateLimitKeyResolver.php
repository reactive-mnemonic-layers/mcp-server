<?php

namespace Alcedo\Rml\McpServer\RateLimit;

use Alcedo\Rml\McpServer\Contract\RateLimitKeyResolver;

/**
 * The key resolver wired in when an application does not provide its own:
 * a safe, inert fallback rather than a correctness trap.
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
