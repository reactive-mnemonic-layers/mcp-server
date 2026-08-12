<?php

namespace Alcedo\Rml\McpServer\Resource;

/**
 * The text contents of a resource, as defined by the MCP specification.
 */
readonly class TextResourceContents extends ResourceContents
{
    public function __construct(
        string $uri,
        private string $text,
        ?string $mimeType = null
    ) {
        parent::__construct($uri, $mimeType);
    }

    public function jsonSerialize(): array
    {
        return array_merge($this->baseFields(), ['text' => $this->text]);
    }
}
