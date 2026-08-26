<?php

namespace Alcedo\Rml\McpServer\Model\Resource;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use JsonSerializable;

/**
 * The base contents of a resource, as defined by the MCP specification.
 *
 * The constructor validates that the uri has a scheme.
 */
abstract readonly class ResourceContents implements JsonSerializable
{
    /**
     * Constructor method.
     *
     * @param string $uri The resource's uri; must include a scheme.
     * @param string|null $mimeType The MIME type of the resource's contents, if known.
     *
     * @throws ValidationException If the uri has no scheme.
     */
    public function __construct(
        protected string $uri,
        protected ?string $mimeType = null
    ) {
        $this->validateUri($this->uri);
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
            throw new ValidationException('Invalid resource uri');
        }
    }

    /**
     * The fields shared by every resource contents variant, ready to be
     * merged with the variant-specific fields in jsonSerialize().
     *
     * @return array
     */
    protected function baseFields(): array
    {
        $return = ['uri' => $this->uri];
        if ($this->mimeType !== null) {
            $return['mimeType'] = $this->mimeType;
        }

        return $return;
    }

    /**
     * Serializes the resource contents into their MCP wire representation.
     *
     * @return array
     */
    abstract public function jsonSerialize(): array;
}
