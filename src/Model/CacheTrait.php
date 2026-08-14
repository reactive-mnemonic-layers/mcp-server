<?php

namespace Alcedo\Rml\McpServer\Model;

trait CacheTrait
{
    protected readonly int $ttlMs;

    protected readonly string $cacheScope;

    public function ttlMs(): int
    {
        return $this->ttlMs;
    }

    public function cacheScope(): string
    {
        return $this->cacheScope;
    }
}
