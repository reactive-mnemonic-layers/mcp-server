<?php

namespace Alcedo\Rml\McpServer\Content;

use Alcedo\Rml\McpServer\Annotations;

/**
 * A text content block, as defined by the MCP specification.
 */
readonly class TextContent implements ContentBlock
{
    public function __construct(
        private string $text,
        private ?Annotations $annotations = null
    ) {
        // ...
    }

    public function type(): string
    {
        return 'text';
    }

    public function jsonSerialize(): array
    {
        $return = ['type' => $this->type(), 'text' => $this->text];
        if ($this->annotations !== null) {
            $return['annotations'] = $this->annotations;
        }

        return $return;
    }
}
