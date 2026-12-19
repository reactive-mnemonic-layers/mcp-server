<?php

namespace Alcedo\Rml\McpServer\Result;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Utility\CacheTrait;

/**
 * Base class for the paginated "list" results, as defined by the MCP
 * specification: a named page of items, an optional pagination cursor,
 * optional response-caching hints, and an open-ended bag of additional
 * properties merged into the serialized output.
 */
abstract readonly class ListAwareCachedResult extends Result
{
    use CacheTrait;

    /**
     * Constructor method.
     *
     * @param string $resultType The type of the result, as defined by the MCP specification.
     * @param array $items The page of items to expose under $name.
     * @param string $name The key the items are serialized under, e.g. "prompts" or "tools".
     * @param string|null $nextCursor An opaque token representing the pagination position after the
     *                                last returned item. If present, there may be more items available.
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
        private array $items,
        private string $name,
        private ?string $nextCursor = null,
        int $ttlMs = 0,
        string $cacheScope = 'public',
        array $meta = [],
        private array $additionalProperties = []
    ) {
        $this->initCache($ttlMs, $cacheScope);

        parent::__construct($resultType, $meta);
    }

    /**
     * @return array The named page of items, the pagination cursor when set, the caching hints
     *               (always present, as required for a CacheableResult), and any additional properties.
     */
    public function properties(): array
    {
        $properties = [
            $this->name => $this->items,
        ];
        if ($this->nextCursor !== null) {
            $properties['nextCursor'] = $this->nextCursor;
        }

        return array_merge($properties, $this->cache->jsonSerialize(), $this->additionalProperties);
    }
}
