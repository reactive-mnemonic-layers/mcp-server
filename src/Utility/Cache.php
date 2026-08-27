<?php

namespace Alcedo\Rml\McpServer\Utility;

use JsonSerializable;

readonly class Cache implements JsonSerializable
{
    public function __construct(public int $ttlMs, public string $scope)
    {
        // ...
    }

    public function jsonSerialize(): mixed
    {
        return $this->ttlMs ? [
            'ttlMs' => $this->ttlMs,
            'cacheScope' => $this->scope,
        ] : [];
    }
}
