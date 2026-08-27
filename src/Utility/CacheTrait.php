<?php

namespace Alcedo\Rml\McpServer\Utility;

/**
 * Adds MCP response-caching hints (a time-to-live in milliseconds and a
 * cache scope) to a model, as defined by the MCP specification.
 */
trait CacheTrait
{
    protected readonly Cache $cache;

    /**
     * @return int|null The time, in milliseconds, that the response may be cached for.
     */
    public function ttlMs(): ?int
    {
        return $this->cache?->ttlMs;
    }

    /**
     * @return string|null The scope the cached response applies to, e.g. "public" or "private".
     */
    public function cacheScope(): ?string
    {
        return $this->cache?->scope;
    }

    public function initCache(int $ttl, string $scope): void
    {
        $this->cache = new Cache($ttl, $scope);
    }
}
