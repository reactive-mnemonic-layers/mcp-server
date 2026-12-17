<?php

namespace Alcedo\Rml\McpServer\Result\Resource;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Result\ListAwareCachedResult;

/**
 * Represents the result of a resource listing operation, with support for pagination,
 * caching hints, and additional metadata.
 *
 * Extends the base `ListAwareCachedResult` to provide specific functionality
 * related to resources.
 */
readonly class ListResourceResult extends ListAwareCachedResult
{
    /**
     * Constructor method.
     *
     * @param string $resultType The type of the result, as defined by the MCP specification.
     * @param Resource[] $resources The resources available on the server.
     * @param string|null $nextCursor An opaque token representing the pagination position after the
     *                                last returned resource. If present, there may be more resources available.
     * @param int $ttlMs A hint indicating how long, in milliseconds, the client MAY cache this
     *                   response before re-fetching.
     * @param string $cacheScope The intended scope of the cached response, "public" or "private".
     * @param array $meta The result's `_meta` bag, included in the serialized output when non-empty.
     * @param array $additionalProperties Extra properties merged into the serialized output.
     *
     * @throws ValidationException If $ttlMs is negative or $cacheScope is not "public" or "private".
     */
    public function __construct(
        string $resultType,
        array $resources,
        ?string $nextCursor = null,
        int $ttlMs = 0,
        string $cacheScope = 'public',
        array $meta = [],
        array $additionalProperties = []
    ) {
        parent::__construct(
            $resultType,
            $resources,
            'resources',
            $nextCursor,
            $ttlMs,
            $cacheScope,
            $meta,
            $additionalProperties
        );
    }
}
