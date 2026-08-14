<?php

namespace Alcedo\Rml\McpServer\Attribute;

use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Icon;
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
    /**
     * Constructor method.
     *
     * @param string $uriTemplate The RFC 6570 uri template, e.g. "file:///{path}".
     * @param string $name A programmatic identifier for the resource template.
     * @param string|null $title A human-readable display name for the resource template.
     * @param string|null $description A human-readable description of what the template resolves to.
     * @param string|null $mimeType The MIME type shared by resources matching this template, if known.
     * @param Annotations|null $annotations Optional hints describing how the resource should be used.
     * @param Icon[] $icons Icons representing the resource template.
     *
     * @throws InvalidArgumentException If the uri template has no expression, the name is empty, or
     *                                  an icon is not an Icon instance.
     */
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

    /**
     * Validates that the uri template is non-empty and contains at least one
     * RFC 6570 expression.
     *
     * @param string $uriTemplate The uri template to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the uri template is invalid.
     */
    private function validateUriTemplate(string $uriTemplate): void
    {
        if (trim($uriTemplate) === '' || !preg_match('/\{[^}]+}/', $uriTemplate)) {
            throw new InvalidArgumentException('Invalid resource uri template');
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
            throw new InvalidArgumentException('Resource template name must not be empty');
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
