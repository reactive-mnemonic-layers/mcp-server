<?php

namespace Alcedo\Rml\McpServer\Model\Resource;

/**
 * The text contents of a resource, as defined by the MCP specification.
 */
readonly class TextResourceContents extends ResourceContents
{
    /**
     * Constructor method.
     *
     * @param string $uri The resource's uri; must include a scheme.
     * @param string $text The resource's text contents.
     * @param string|null $mimeType The MIME type of the resource's contents, if known.
     */
    public function __construct(
        string $uri,
        private string $text,
        ?string $mimeType = null
    ) {
        parent::__construct($uri, $mimeType);
    }

    /**
     * Serializes the resource contents into their MCP wire representation.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        return array_merge($this->baseFields(), ['text' => $this->text]);
    }
}
