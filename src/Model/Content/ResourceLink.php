<?php

namespace Alcedo\Rml\McpServer\Model\Content;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;

/**
 * A reference to a resource, embedded as content, as defined by the
 * MCP specification.
 *
 * The constructor validates that the uri has a scheme, that the name is
 * non-empty, and that the size, when given, is not negative.
 */
readonly class ResourceLink implements ContentBlock
{
    /**
     * Constructor method.
     *
     * @param string $uri The linked resource's uri; must include a scheme.
     * @param string $name A programmatic identifier for the linked resource.
     * @param string|null $title A human-readable display name for the linked resource.
     * @param string|null $description A human-readable description of the linked resource's contents.
     * @param string|null $mimeType The MIME type of the linked resource's contents, if known.
     * @param int|null $size The size of the linked resource's contents in bytes, if known.
     * @param Annotations|null $annotations Optional hints describing how the content should be used.
     *
     * @throws ValidationException If the uri has no scheme, the name is empty, or the size
     *                                  is negative.
     */
    public function __construct(
        private string $uri,
        private string $name,
        private ?string $title = null,
        private ?string $description = null,
        private ?string $mimeType = null,
        private ?int $size = null,
        private ?Annotations $annotations = null,
        private array $meta = []
    ) {
        $this->validateUri($this->uri);
        $this->validateName($this->name);
        $this->validateSize($this->size);
    }

    /**
     * Validates that the uri includes a scheme.
     *
     * @param string $uri The uri to validate.
     *
     * @return void
     *
     * @throws ValidationException If the uri has no scheme.
     */
    private function validateUri(string $uri): void
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9+.\-]*:/', $uri)) {
            throw new ValidationException('Invalid resource link uri');
        }
    }

    /**
     * Validates that the name is not empty.
     *
     * @param string $name The name to validate.
     *
     * @return void
     *
     * @throws ValidationException If the name is empty.
     */
    private function validateName(string $name): void
    {
        if (trim($name) === '') {
            throw new ValidationException('Resource link name must not be empty');
        }
    }

    /**
     * Validates that the size, when given, is not negative.
     *
     * @param int|null $size The size to validate.
     *
     * @return void
     *
     * @throws ValidationException If the size is negative.
     */
    private function validateSize(?int $size): void
    {
        if ($size !== null && $size < 0) {
            throw new ValidationException('Resource link size must not be negative');
        }
    }

    /**
     * The MCP content type discriminator.
     *
     * @return string
     */
    public function type(): string
    {
        return 'resource_link';
    }

    /**
     * The linked resource's fields as validation parameters, omitting unset
     * optional fields.
     *
     * @return array
     */
    public function outputParameters(): array
    {
        $parameters = ['uri' => $this->uri, 'name' => $this->name];
        if ($this->title !== null) {
            $parameters['title'] = $this->title;
        }
        if ($this->description !== null) {
            $parameters['description'] = $this->description;
        }
        if ($this->mimeType !== null) {
            $parameters['mimeType'] = $this->mimeType;
        }
        if ($this->size !== null) {
            $parameters['size'] = $this->size;
        }
        if ($this->meta !== []) {
            $parameters['meta'] = $this->meta;
        }

        return $parameters;
    }

    /**
     * Serializes the content into its MCP wire representation, omitting unset optional fields.
     *
     * @return array
     */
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
        if ($this->meta !== []) {
            $return['_meta'] = $this->meta;
        }

        return $return;
    }

    public static function build(
        string $messageTemplate,
        array $arguments,
        ?Annotations $annotations = null
    ): ContentBlock {
        $data = json_decode($messageTemplate, true);
        $properties = array_merge($data, $arguments);
        $properties['annotations'] = $annotations;

        return new self(...$properties);
    }
}
