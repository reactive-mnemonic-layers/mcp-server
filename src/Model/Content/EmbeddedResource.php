<?php

namespace Alcedo\Rml\McpServer\Model\Content;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Resource\ResourceContents;

/**
 * The contents of a resource, embedded as content, as defined by the
 * MCP specification.
 */
readonly class EmbeddedResource implements ContentBlock
{
    /**
     * Constructor method.
     *
     * @param ResourceContents $resource The embedded resource's contents.
     * @param Annotations|null $annotations Optional hints describing how the content should be used.
     */
    public function __construct(
        private ResourceContents $resource,
        private ?Annotations $annotations = null,
        private array $meta = []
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
        return 'resource';
    }

    /**
     * The embedded resource's contents as validation parameters.
     *
     * @return array
     */
    public function outputParameters(): array
    {
        return $this->resource->jsonSerialize();
    }

    /**
     * Serializes the content into its MCP wire representation, omitting unset optional fields.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $return = ['type' => $this->type(), 'resource' => $this->resource];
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
        $resourceContent = ResourceContents::create(array_merge($data, $arguments));

        return new self($resourceContent, $annotations, $arguments['meta'] ?? []);
    }
}
