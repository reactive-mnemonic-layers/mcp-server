<?php

namespace Alcedo\Rml\McpServer\Resource;

use InvalidArgumentException;
use JsonSerializable;

/**
 * The base contents of a resource, as defined by the MCP specification.
 *
 * The constructor validates that the uri has a scheme.
 */
abstract readonly class ResourceContents implements JsonSerializable
{
    public function __construct(
        protected string $uri,
        protected ?string $mimeType = null
    ) {
        $this->validateUri($this->uri);
    }

    private function validateUri(string $uri): void
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9+.\-]*:/', $uri)) {
            throw new InvalidArgumentException('Invalid resource uri');
        }
    }

    protected function baseFields(): array
    {
        $return = ['uri' => $this->uri];
        if ($this->mimeType !== null) {
            $return['mimeType'] = $this->mimeType;
        }

        return $return;
    }

    abstract public function jsonSerialize(): array;
}
