<?php

namespace Alcedo\Rml\McpServer\Result;

use Alcedo\Rml\McpServer\Contract\Model;

/**
 * Represents a result structure that can be serialized into JSON.
 * Allows managing metadata and properties associated with the result.
 *
 * Implements the JsonSerializable interface to control how the result object
 * is serialized into a JSON representation.
 */
abstract readonly class Result implements \JsonSerializable, Model
{
    /**
     * Creates a new result object
     *
     * @param string $resultType The result's type discriminator.
     */
    public function __construct(private string $resultType)
    {
        // ...
    }

    /**
     * Serializes the result into an associative array, merging the resultType,
     * an optional `_meta` bag, and the result's own properties.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $required = ['resultType' => $this->resultType];
        if (!empty($this->meta())) {
            $required['_meta'] = $this->meta();
        }

        return array_merge($required, $this->properties());
    }
}
