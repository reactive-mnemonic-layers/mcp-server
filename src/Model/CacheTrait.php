<?php

namespace Alcedo\Rml\McpServer\Model;

/**
 * Adds MCP response-caching hints (a time-to-live in milliseconds and a
 * cache scope) to a model, as defined by the MCP specification.
 */
trait CacheTrait
{
    protected readonly int $ttlMs;

    protected readonly string $cacheScope;

    /**
     * @return int The time, in milliseconds, that the response may be cached for.
     */
    public function ttlMs(): int
    {
        return $this->ttlMs;
    }

    /**
     * @return string The scope the cached response applies to, e.g. "public" or "private".
     */
    public function cacheScope(): string
    {
        return $this->cacheScope;
    }
}
