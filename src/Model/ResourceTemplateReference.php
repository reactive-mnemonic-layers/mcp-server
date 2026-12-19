<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;

/**
 * Identifies a resource or resource template whose argument is being
 * completed, as part of a "completion/complete" request, as defined by
 * the MCP specification.
 *
 * The constructor validates that the uri (or uri template) is not empty.
 */
final readonly class ResourceTemplateReference implements \JsonSerializable
{
    /**
     * Constructor method.
     *
     * @param string $uri The referenced resource's uri, or uri template.
     *
     * @throws ValidationException If the uri is empty.
     */
    public function __construct(public string $uri)
    {
        if (trim($this->uri) === '') {
            throw new ValidationException('Resource template reference uri must not be empty');
        }
    }

    /**
     * Builds a reference from the wire representation of a "completion/complete"
     * request's `ref` parameter.
     *
     * @param array $data The decoded `ref` parameter.
     *
     * @return self
     *
     * @throws ValidationException If the uri is empty or not a string.
     */
    public static function fromArray(array $data): self
    {
        if (!is_string($data['uri'] ?? '')) {
            throw new ValidationException('Resource template reference uri must be a string');
        }

        return new self($data['uri'] ?? '');
    }

    /**
     * Serializes the reference into its MCP wire representation.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        return ['type' => 'ref/resource', 'uri' => $this->uri];
    }
}
