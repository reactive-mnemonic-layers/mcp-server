<?php

namespace Alcedo\Rml\McpServer\Model;

/**
 * Default implementation of the {@see \Alcedo\Rml\McpServer\Contract\ProvideMeta}
 * contract: the `_meta` entries a class contributes to the result of its own
 * execution. Backed by its own storage, kept separate from the incoming
 * request's `_meta` bag (see {@see RequestMetaAwareTrait}) so that reading a
 * request's `_meta` never overwrites what a class has to contribute.
 */
trait MetaAwareTrait
{
    protected array $meta = [];

    public function getMeta(): array
    {
        return $this->meta;
    }
}
