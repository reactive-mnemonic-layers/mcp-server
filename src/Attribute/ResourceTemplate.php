<?php

namespace Alcedo\Rml\McpServer\Attribute;

use Alcedo\Rml\McpServer\Annotations;
use Alcedo\Rml\McpServer\Icon;
use Attribute;
use InvalidArgumentException;

/**
 * Declares a method as an MCP resource with an RFC 6570 uri template, as
 * defined by the MCP specification.
 *
 * The constructor validates that the uri template contains at least one
 * expression, that the name is non-empty, and that every icon is an
 * Icon instance.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class ResourceTemplate
{
    public function __construct(
        public string $uriTemplate,
        public string $name,
        public ?string $title = null,
        public ?string $description = null,
        public ?string $mimeType = null,
        public ?Annotations $annotations = null,
        public array $icons = []
    ) {
        $this->validateUriTemplate($this->uriTemplate);
        $this->validateName($this->name);
        $this->validateIcons($this->icons);
    }

    private function validateUriTemplate(string $uriTemplate): void
    {
        if (trim($uriTemplate) === '' || !preg_match('/\{[^}]+}/', $uriTemplate)) {
            throw new InvalidArgumentException('Invalid resource uri template');
        }
    }

    private function validateName(string $name): void
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Resource template name must not be empty');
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
