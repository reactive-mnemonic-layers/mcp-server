<?php

namespace Alcedo\Rml\McpServer\Resource;

use InvalidArgumentException;

/**
 * The binary contents of a resource, as defined by the MCP specification.
 *
 * The constructor validates that the blob is base64-encoded.
 */
readonly class BlobResourceContents extends ResourceContents
{
    public function __construct(
        string $uri,
        private string $blob,
        ?string $mimeType = null
    ) {
        parent::__construct($uri, $mimeType);
        $this->validateBlob($this->blob);
    }

    private function validateBlob(string $blob): void
    {
        if ($blob === '' || base64_decode($blob, true) === false) {
            throw new InvalidArgumentException('Blob must be base64-encoded');
        }
    }

    public function jsonSerialize(): array
    {
        return array_merge($this->baseFields(), ['blob' => $this->blob]);
    }
}
