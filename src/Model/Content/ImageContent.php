<?php

namespace Alcedo\Rml\McpServer\Model\Content;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;

/**
 * An image content block, as defined by the MCP specification.
 *
 * The constructor validates that the data is base64-encoded and that the
 * mime type is a well-formed "image/..." media type.
 */
readonly class ImageContent implements ContentBlock
{
    use DataMimeTypeBuilderTrait;

    /**
     * Constructor method.
     *
     * @param string $data The base64-encoded image data.
     * @param string $mimeType The image's MIME type, e.g. "image/png".
     * @param Annotations|null $annotations Optional hints describing how the content should be used.
     *
     * @throws ValidationException If the data is not base64-encoded or the mime type is invalid.
     */
    public function __construct(
        private string $data,
        private string $mimeType,
        private ?Annotations $annotations = null,
        private array $meta = []
    ) {
        $this->validateData($this->data);
        $this->validateMimeType($this->mimeType);
    }

    /**
     * Validates that the data is base64-encoded.
     *
     * @param string $data The data to validate.
     *
     * @return void
     *
     * @throws ValidationException If the data is not base64-encoded.
     */
    private function validateData(string $data): void
    {
        if ($data === '' || base64_decode($data, true) === false) {
            throw new ValidationException('Image data must be base64-encoded');
        }
    }

    /**
     * Validates that the mime type is a well-formed "image/..." media type.
     *
     * @param string $mimeType The mime type to validate.
     *
     * @return void
     *
     * @throws ValidationException If the mime type is invalid.
     */
    private function validateMimeType(string $mimeType): void
    {
        if (!preg_match('/^image\/[-\w.+]+$/i', $mimeType)) {
            throw new ValidationException('Invalid image mime type');
        }
    }

    /**
     * The MCP content type discriminator.
     *
     * @return string
     */
    public function type(): string
    {
        return 'image';
    }

    /**
     * The image payload as validation parameters.
     *
     * @return array
     */
    public function outputParameters(): array
    {
        return array_filter(
            ['data' => $this->data, 'mimeType' => $this->mimeType, 'meta' => $this->meta],
            static fn (mixed $value): bool => $value !== null && $value !== []
        );
    }

    /**
     * Serializes the content into its MCP wire representation, omitting unset optional fields.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $return = ['type' => $this->type(), 'data' => $this->data, 'mimeType' => $this->mimeType];
        if ($this->annotations !== null) {
            $return['annotations'] = $this->annotations;
        }
        if ($this->meta !== []) {
            $return['_meta'] = $this->meta;
        }

        return $return;
    }
}
