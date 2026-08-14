<?php

namespace Alcedo\Rml\McpServer\Attribute;

use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Icon;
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
    /**
     * Constructor method.
     *
     * @param string $uri The resource's uri; must include a scheme.
     * @param string $name A programmatic identifier for the resource.
     * @param string|null $title A human-readable display name for the resource.
     * @param string|null $description A human-readable description of the resource's contents.
     * @param string|null $mimeType The MIME type of the resource's contents, if known ahead of time.
     * @param int|null $size The size of the resource's contents in bytes, if known ahead of time.
     * @param Annotations|null $annotations Optional hints describing how the resource should be used.
     * @param Icon[] $icons Icons representing the resource.
     *
     * @throws InvalidArgumentException If the uri has no scheme, the name is empty, the size is
     *                                  negative, or an icon is not an Icon instance.
     */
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

    /**
     * Validates that the uri includes a scheme.
     *
     * @param string $uri The uri to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the uri has no scheme.
     */
    private function validateUri(string $uri): void
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9+.\-]*:/', $uri)) {
            throw new InvalidArgumentException('Invalid resource uri');
        }
    }

    /**
     * Validates that the name is not empty.
     *
     * @param string $name The name to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the name is empty.
     */
    private function validateName(string $name): void
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Resource name must not be empty');
        }
    }

    /**
     * Validates that the size, when given, is not negative.
     *
     * @param int|null $size The size to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the size is negative.
     */
    private function validateSize(?int $size): void
    {
        if ($size !== null && $size < 0) {
            throw new InvalidArgumentException('Resource size must not be negative');
        }
    }

    /**
     * Validates that every icon is an Icon instance.
     *
     * @param Icon[] $icons The icons to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If an icon is not an Icon instance.
     */
    private function validateIcons(array $icons): void
    {
        foreach ($icons as $icon) {
            if (!$icon instanceof Icon) {
                throw new InvalidArgumentException('Every icon must be an instance of ' . Icon::class);
            }
        }
    }
}
