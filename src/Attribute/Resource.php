<?php

namespace Alcedo\Rml\McpServer\Attribute;

use Alcedo\Rml\McpServer\Annotations;
use Alcedo\Rml\McpServer\Icon;
use Attribute;
use InvalidArgumentException;

/**
 * Declares a method as an MCP resource with a static uri, as defined by
 * the MCP specification.
 *
 * The constructor validates that the uri has a scheme, that the name is
 * non-empty, that the size, when given, is not negative, and that every
 * icon is an Icon instance.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Resource
{
    public function __construct(
        public string $uri,
        public string $name,
        public ?string $title = null,
        public ?string $description = null,
        public ?string $mimeType = null,
        public ?int $size = null,
        public ?Annotations $annotations = null,
        public array $icons = []
    ) {
        $this->validateUri($this->uri);
        $this->validateName($this->name);
        $this->validateSize($this->size);
        $this->validateIcons($this->icons);
    }

    private function validateUri(string $uri): void
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9+.\-]*:/', $uri)) {
            throw new InvalidArgumentException('Invalid resource uri');
        }
    }

    private function validateName(string $name): void
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Resource name must not be empty');
        }
    }

    private function validateSize(?int $size): void
    {
        if ($size !== null && $size < 0) {
            throw new InvalidArgumentException('Resource size must not be negative');
        }
    }

    private function validateIcons(array $icons): void
    {
        foreach ($icons as $icon) {
            if (!$icon instanceof Icon) {
                throw new InvalidArgumentException('Every icon must be an instance of ' . Icon::class);
            }
        }
    }
}
