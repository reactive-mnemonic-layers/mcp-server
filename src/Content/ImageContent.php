<?php

namespace Alcedo\Rml\McpServer\Content;

use Alcedo\Rml\McpServer\Annotations;
use InvalidArgumentException;

/**
 * An image content block, as defined by the MCP specification.
 *
 * The constructor validates that the data is base64-encoded and that the
 * mime type is a well-formed "image/..." media type.
 */
readonly class ImageContent implements ContentBlock
{
    public function __construct(
        private string $data,
        private string $mimeType,
        private ?Annotations $annotations = null
    ) {
        $this->validateData($this->data);
        $this->validateMimeType($this->mimeType);
    }

    private function validateData(string $data): void
    {
        if ($data === '' || base64_decode($data, true) === false) {
            throw new InvalidArgumentException('Image data must be base64-encoded');
        }
    }

    private function validateMimeType(string $mimeType): void
    {
        if (!preg_match('/^image\/[-\w.+]+$/i', $mimeType)) {
            throw new InvalidArgumentException('Invalid image mime type');
        }
    }

    public function type(): string
    {
        return 'image';
    }

    public function jsonSerialize(): array
    {
        $return = ['type' => $this->type(), 'data' => $this->data, 'mimeType' => $this->mimeType];
        if ($this->annotations !== null) {
            $return['annotations'] = $this->annotations;
        }

        return $return;
    }
}
