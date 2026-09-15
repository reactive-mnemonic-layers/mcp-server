<?php

namespace Alcedo\Rml\McpServer\Model;

/**
 * Default implementation of the {@see \Alcedo\Rml\McpServer\Contract\RequireMeta}
 * contract: the incoming request's `_meta` bag, handed to a class before it
 * executes. Backed by its own storage, kept separate from whatever the class
 * itself contributes to the result (see {@see MetaAwareTrait}), so that
 * receiving a request's `_meta` never overwrites that contribution.
 */
trait RequestMetaAwareTrait
{
    protected array $requestMeta = [];

    public function setMeta(array $meta): void
    {
        $this->requestMeta = $meta;
    }

    public function getRequestMeta(): array
    {
        return $this->requestMeta;
    }
}
