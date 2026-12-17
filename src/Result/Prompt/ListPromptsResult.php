<?php

namespace Alcedo\Rml\McpServer\Result\Prompt;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Result\ListAwareCachedResult;
use Alcedo\Rml\McpServer\Utility\CacheTrait;

/**
 * The result returned by the server for a "prompts/list" request, as defined
 * by the MCP specification: the page of available prompts, an optional
 * pagination cursor, and optional response-caching hints.
 */
readonly class ListPromptsResult extends ListAwareCachedResult
{
    /**
     * Constructor method.
     *
     * @param string $resultType The type of the result, as defined by the MCP specification.
     * @param Prompt[] $prompts The prompts available on the server.
     * @param string|null $nextCursor An opaque token representing the pagination position after the
     *                                last returned prompt. If present, there may be more prompts available.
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
        array $prompts,
        ?string $nextCursor = null,
        int $ttlMs = 0,
        string $cacheScope = 'public',
        array $meta = [],
        array $additionalProperties = []
    ) {
        parent::__construct(
            $resultType,
            $prompts,
            'prompts',
            $nextCursor,
            $ttlMs,
            $cacheScope,
            $meta,
            $additionalProperties
        );
    }
}
