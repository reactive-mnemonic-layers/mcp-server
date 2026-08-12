<?php

namespace Alcedo\Rml\McpServer\Content;

use Alcedo\Rml\McpServer\Annotations;
use InvalidArgumentException;

/**
 * A reference to a resource, embedded as content, as defined by the
 * MCP specification.
 *
 * The constructor validates that the uri has a scheme, that the name is
 * non-empty, and that the size, when given, is not negative.
 */
readonly class ResourceLink implements ContentBlock
{
    public function __construct(
        private string $uri,
        private string $name,
        private ?string $title = null,
        private ?string $description = null,
        private ?string $mimeType = null,
        private ?int $size = null,
        private ?Annotations $annotations = null
    ) {
        $this->validateUri($this->uri);
        $this->validateName($this->name);
        $this->validateSize($this->size);
    }

    private function validateUri(string $uri): void
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9+.\-]*:/', $uri)) {
            throw new InvalidArgumentException('Invalid resource link uri');
        }
    }

    private function validateName(string $name): void
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Resource link name must not be empty');
        }
    }

    private function validateSize(?int $size): void
    {
        if ($size !== null && $size < 0) {
            throw new InvalidArgumentException('Resource link size must not be negative');
        }
    }

    public function type(): string
    {
        return 'resource_link';
    }

    public function jsonSerialize(): array
    {
        $return = ['type' => $this->type(), 'uri' => $this->uri, 'name' => $this->name];
        if ($this->title !== null) {
            $return['title'] = $this->title;
        }
        if ($this->description !== null) {
            $return['description'] = $this->description;
        }
        if ($this->mimeType !== null) {
            $return['mimeType'] = $this->mimeType;
        }
        if ($this->size !== null) {
            $return['size'] = $this->size;
        }
        if ($this->annotations !== null) {
            $return['annotations'] = $this->annotations;
        }

        return $return;
    }
}
