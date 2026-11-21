<?php

namespace Alcedo\Rml\McpServer\Utility;

use JsonSerializable;

/**
 * Value object holding the MCP response-caching hints for a model: a
 * time-to-live in milliseconds and a cache scope, as defined by the MCP
 * specification.
 */
readonly class Cache implements JsonSerializable
{
    /**
     * Constructor method.
     *
     * @param int $ttlMs The time, in milliseconds, that the response may be cached for.
     * @param string $scope The scope the cached response applies to, e.g. "public" or "private".
     */
    public function __construct(public int $ttlMs, public string $scope)
    {
        // ...
    }

    /**
     * Serializes the caching hints. Both fields are always present, since
     * the MCP specification requires `ttlMs` and `cacheScope` on every
     * `CacheableResult` — `ttlMs: 0` is a meaningful value ("treat as
     * immediately stale"), not an absence of caching information.
     *
     * @return mixed
     */
    public function jsonSerialize(): mixed
    {
        return [
            'ttlMs' => $this->ttlMs,
            'cacheScope' => $this->scope,
        ];
    }
}
