<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;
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
    /**
     * Constructor method.
     *
     * @param string $src The icon's source; must be an http(s) URL or a data URI.
     * @param string|null $mimeType The icon's MIME type, e.g. "image/png".
     * @param array $sizes The sizes the icon is available in, e.g. ["48x48"].
     * @param string|null $theme The theme the icon is designed for, e.g. "light" or "dark".
     *
     * @throws InvalidArgumentException If the source is not a valid http(s) URL or data URI.
     */
    public function __construct(
        private string $src,
        private ?string $mimeType = null,
        private array $sizes = [],
        private ?string $theme = null
    ) {
        $this->validateSrc($this->src);
    }

    /**
     * Validates that the given source is an http(s) URL or a data URI.
     *
     * @param string $src The source to validate.
     *
     * @return void
     *
     * @throws ValidationException If the source is invalid.
     */
    private function validateSrc(string $src): void
    {
        $regex = '/^(http(s?):\/\/|data:).*/i';
        if (!preg_match($regex, $src)) {
            throw new ValidationException('Invalid icon source');
        }
    }

    /**
     * Serializes the icon into its MCP wire representation, omitting unset optional fields.
     *
     * @return array
     */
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
