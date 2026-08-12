<?php

namespace Alcedo\Rml\McpServer;

use InvalidArgumentException;
use JsonSerializable;

/**
 * Represents an icon with its source URL, optional MIME type, sizes, and theme.
 * Implements the JsonSerializable interface to facilitate JSON encoding.
 *
 * The constructor ensures that the source URL is valid using the validateSrc method.
 * The jsonSerialize method serializes the icon details into an associative array format.
 */
readonly class Icon implements JsonSerializable
{
    public function __construct(
        private string $src,
        private ?string $mimeType = null,
        private array $sizes = [],
        private ?string $theme = null
    ) {
        $this->validateSrc($this->src);
    }

    private function validateSrc(string $src): void
    {
        $regex = '/^(http(s?):\/\/|data:).*/i';
        if (!preg_match($regex, $src)) {
            throw new InvalidArgumentException('Invalid icon source');
        }
    }

    public function jsonSerialize(): array
    {
        $return = ['src' => $this->src];
        if ($this->mimeType !== null) {
            $return['mimeType'] = $this->mimeType;
        }
        if ($this->sizes !== []) {
            $return['sizes'] = $this->sizes;
        }
        if ($this->theme !== null) {
            $return['theme'] = $this->theme;
        }

        return $return;
    }
}
