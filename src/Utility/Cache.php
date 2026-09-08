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
     * Serializes the caching hints, or an empty array when no TTL is set.
     *
     * @return mixed
     */
    public function jsonSerialize(): mixed
    {
        return $this->ttlMs ? [
            'ttlMs' => $this->ttlMs,
            'cacheScope' => $this->scope,
        ] : [];
    }
}
