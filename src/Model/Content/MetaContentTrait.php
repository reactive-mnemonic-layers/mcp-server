<?php

namespace Alcedo\Rml\McpServer\Model\Content;

/**
 * Shared serialization of a content block's `_meta` bag, used by every
 * {@see ContentBlock} variant so the wire key (and the rule that an empty
 * bag is omitted entirely) stays consistent across all of them.
 */
trait MetaContentTrait
{
    /**
     * @return array The `_meta` entry for the wire representation, keyed as
     *               the MCP specification requires, or an empty array when
     *               no meta is set (nothing to merge in).
     */
    private function metaProperty(): array
    {
        return $this->meta !== [] ? ['_meta' => $this->meta] : [];
    }
}
