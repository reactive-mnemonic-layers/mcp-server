<?php

namespace Alcedo\Rml\McpServer\Result\Prompt;

use Alcedo\Rml\McpServer\Result\ListAwareCachableResult;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Utility\CacheTrait;

readonly class ListPromptsResult extends ListAwareCachableResult
{
    use CacheTrait;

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
