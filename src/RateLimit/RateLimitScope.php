<?php

namespace Alcedo\Rml\McpServer\RateLimit;

/**
 * What a {@see RateLimitConfig} shares a single counter across, consulted
 * by a {@see \Alcedo\Rml\McpServer\Contract\RateLimitKeyResolver} to build
 * the storage key for a given call.
 *
 * `PER_CLIENT`, `PER_TOOL_CLIENT`, and `PER_IDENTITY` all require the
 * application's own key resolver to distinguish callers: this package has
 * no notion of caller identity (see {@see RateLimitContext}), so its
 * shipped {@see ToolOnlyRateLimitKeyResolver} collapses every scope down to
 * a tool-only key.
 */
enum RateLimitScope: string
{
    case GLOBAL = 'global';
    case PER_TOOL = 'per_tool';
    case PER_CLIENT = 'per_client';
    case PER_TOOL_CLIENT = 'per_tool_client';
    case PER_IDENTITY = 'per_identity';
}
