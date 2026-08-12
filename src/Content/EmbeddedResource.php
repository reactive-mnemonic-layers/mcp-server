<?php

namespace Alcedo\Rml\McpServer\Content;

use Alcedo\Rml\McpServer\Annotations;
use Alcedo\Rml\McpServer\Resource\ResourceContents;

/**
 * The contents of a resource, embedded as content, as defined by the
 * MCP specification.
 */
readonly class EmbeddedResource implements ContentBlock
{
    public function __construct(
        private ResourceContents $resource,
        private ?Annotations $annotations = null
    ) {
        // ...
    }

    public function type(): string
    {
        return 'resource';
    }

    public function jsonSerialize(): array
    {
        $return = ['type' => $this->type(), 'resource' => $this->resource];
        if ($this->annotations !== null) {
            $return['annotations'] = $this->annotations;
        }

        return $return;
    }
}
