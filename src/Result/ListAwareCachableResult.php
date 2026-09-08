<?php

namespace Alcedo\Rml\McpServer\Result;

use Alcedo\Rml\McpServer\Utility\CacheTrait;

abstract readonly class ListAwareCachableResult extends Result
{
    use CacheTrait;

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
