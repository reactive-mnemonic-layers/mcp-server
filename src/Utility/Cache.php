<?php

namespace Alcedo\Rml\McpServer\Utility;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use JsonSerializable;

/**
 * Value object holding the MCP response-caching hints for a model: a
 * time-to-live in milliseconds and a cache scope, as defined by the MCP
 * specification.
 */
readonly class Cache implements JsonSerializable
{
    /**
     * The cache scopes allowed by the MCP specification for a `CacheableResult`.
     */
    public const array SCOPES = ['public', 'private'];

    /**
     * Constructor method.
     *
     * @param int $ttlMs The time, in milliseconds, that the response may be cached for. Must be
     *                   zero or positive.
     * @param string $scope The scope the cached response applies to: "public" or "private".
     *
     * @throws ValidationException If $ttlMs is negative or $scope is not "public" or "private".
     */
    public function __construct(public int $ttlMs, public string $scope)
    {
        $this->validate();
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

    /**
     * Validates the caching hints against the MCP specification, so that an
     * invalid value fails where it is configured rather than in the client
     * that rejects the response.
     *
     * @return void
     *
     * @throws ValidationException If $ttlMs is negative or $scope is not "public" or "private".
     */
    private function validate(): void
    {
        if ($this->ttlMs < 0) {
            throw new ValidationException('Invalid cache ttlMs: must be zero or positive');
        }

        if (!in_array($this->scope, self::SCOPES, true)) {
            throw new ValidationException('Invalid cache scope: must be "public" or "private"');
        }
    }
}
