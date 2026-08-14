<?php

namespace Alcedo\Rml\McpServer\Model\Content;

use Alcedo\Rml\McpServer\Model\Annotations;

/**
 * A text content block, as defined by the MCP specification.
 */
readonly class TextContent implements ContentBlock
{
    /**
     * Constructor method.
     *
     * @param string $text The text content.
     * @param Annotations|null $annotations Optional hints describing how the content should be used.
     */
    public function __construct(
        private string $text,
        private ?Annotations $annotations = null
    ) {
        // ...
    }

    /**
     * The MCP content type discriminator.
     *
     * @return string
     */
    public function type(): string
    {
        return 'text';
    }

    /**
     * Serializes the content into its MCP wire representation, omitting unset optional fields.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $return = ['type' => $this->type(), 'text' => $this->text];
        if ($this->annotations !== null) {
            $return['annotations'] = $this->annotations;
        }

        return $return;
    }
}
