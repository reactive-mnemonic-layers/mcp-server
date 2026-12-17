<?php

namespace Alcedo\Rml\McpServer\Result\Resource;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Resource\ResourceContents;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Utility\CacheTrait;

/**
 * The result returned by the server for a "resources/read" request, as
 * defined by the MCP specification: the contents read for the requested
 * resource uri, with the response-caching hints required for a
 * `CacheableResult`.
 */
readonly class ReadResourceResult extends Result
{
    use CacheTrait;

    /**
     * Constructor method.
     *
     * @param string $resultType The type of the result, as defined by the MCP specification.
     * @param ResourceContents[] $contents The contents read for the requested resource.
     * @param int $ttlMs A hint indicating how long, in milliseconds, the client MAY cache this
     *                   response before re-fetching.
     * @param string $cacheScope The intended scope of the cached response, "public" or "private".
     * @param array $meta The result's `_meta` bag, included in the serialized output when non-empty.
     * @param array $additionalProperties Extra properties merged into the serialized output.
     *
     * @throws ValidationException If an entry of $contents is not a ResourceContents instance, $ttlMs
     *                             is negative, or $cacheScope is not "public" or "private".
     */
    public function __construct(
        string $resultType,
        private array $contents,
        int $ttlMs = 0,
        string $cacheScope = 'public',
        array $meta = [],
        private array $additionalProperties = []
    ) {
        $this->validateContents();
        $this->initCache($ttlMs, $cacheScope);

        parent::__construct($resultType, $meta);
    }

    /**
     * @return array The contents read for the requested resource, the caching hints (always
     *               present, as required for a CacheableResult), and any additional properties.
     */
    public function properties(): array
    {
        return array_merge(
            ['contents' => $this->contents],
            $this->cache->jsonSerialize(),
            $this->additionalProperties
        );
    }

    /**
     * Validates that every entry of the contents is a ResourceContents instance.
     *
     * @return void
     *
     * @throws ValidationException If an entry is not a ResourceContents instance.
     */
    private function validateContents(): void
    {
        foreach ($this->contents as $content) {
            if (!$content instanceof ResourceContents) {
                throw new ValidationException('Invalid resource contents');
            }
        }
    }
}
