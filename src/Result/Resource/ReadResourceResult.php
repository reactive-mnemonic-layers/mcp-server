<?php

namespace Alcedo\Rml\McpServer\Result\Resource;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Resource\ResourceContents;
use Alcedo\Rml\McpServer\Result\Result;
use InvalidArgumentException;

/**
 * The result returned by the server for a "resources/read" request, as
 * defined by the MCP specification: the contents read for the requested
 * resource uri.
 */
readonly class ReadResourceResult extends Result
{
    /**
     * Constructor method.
     *
     * @param string $resultType The type of the result, as defined by the MCP specification.
     * @param ResourceContents[] $contents The contents read for the requested resource.
     * @param array $meta The result's `_meta` bag, included in the serialized output when non-empty.
     * @param array $additionalProperties Extra properties merged into the serialized output.
     *
     * @throws ValidationException If an entry of $contents is not a ResourceContents instance.
     */
    public function __construct(
        string $resultType,
        private array $contents,
        array $meta = [],
        private array $additionalProperties = []
    ) {
        $this->validateContents();
        parent::__construct($resultType, $meta);
    }

    /**
     * @return array The contents read for the requested resource, plus any additional properties.
     */
    public function properties(): array
    {
        return array_merge(['contents' => $this->contents], $this->additionalProperties);
    }

    /**
     * Validates that every entry of the contents is a ResourceContents instance.
     *
     * @return void
     *
     * @throws ValidationException If an entry is not a ResourceContents instance.
     */
    private function validateContents(): void
    {
        foreach ($this->contents as $content) {
            if (!$content instanceof ResourceContents) {
                throw new ValidationException('Invalid resource contents');
            }
        }
    }
}
