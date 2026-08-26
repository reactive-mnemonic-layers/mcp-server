<?php

namespace Alcedo\Rml\McpServer\Model\Resource;

use Alcedo\Rml\McpServer\Exception\ValidationException;

/**
 * The binary contents of a resource, as defined by the MCP specification.
 *
 * The constructor validates that the blob is base64-encoded.
 */
readonly class BlobResourceContents extends ResourceContents
{
    /**
     * Constructor method.
     *
     * @param string $uri The resource's uri; must include a scheme.
     * @param string $blob The resource's base64-encoded binary contents.
     * @param string|null $mimeType The MIME type of the resource's contents, if known.
     *
     * @throws ValidationException If the blob is not base64-encoded.
     */
    public function __construct(
        string $uri,
        private string $blob,
        ?string $mimeType = null
    ) {
        parent::__construct($uri, $mimeType);
        $this->validateBlob($this->blob);
    }

    /**
     * Validates that the blob is base64-encoded.
     *
     * @param string $blob The blob to validate.
     *
     * @return void
     *
     * @throws ValidationException If the blob is not base64-encoded.
     */
    private function validateBlob(string $blob): void
    {
        if ($blob === '' || base64_decode($blob, true) === false) {
            throw new ValidationException('Blob must be base64-encoded');
        }
    }

    /**
     * Serializes the resource contents into their MCP wire representation.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        return array_merge($this->baseFields(), ['blob' => $this->blob]);
    }
}
