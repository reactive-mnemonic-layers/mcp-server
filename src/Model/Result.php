<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Contract\Model;

/**
 * Represents a result structure that can be serialized into JSON.
 * Allows managing metadata and properties associated with the result.
 *
 * Implements the JsonSerializable interface to control how the result object
 * is serialized into a JSON representation.
 */
class Result implements \JsonSerializable
{
    /**
     * Creates a new result object
     *
     * @param string $resultType The result's type discriminator.
     * @param array $properties The result's own properties, merged into the serialized output.
     * @param array $meta The result's `_meta` bag, included in the serialized output when non-empty.
     */
    public function __construct(
        private readonly string $resultType,
        private array $properties,
        private array $meta = []
    ) {
        // ...
    }

    public static function fromModel(string $resultType, Model $model): self
    {
        return new self($resultType, $model->properties(), $model->meta());
    }

    /**
     * Sets a metadata entry, replacing any existing value for the same key.
     *
     * @param string $key The metadata key to set.
     * @param mixed $value The value to associate with the key.
     *
     * @return self
     */
    public function withMeta(string $key, mixed $value): self
    {
        $this->meta[$key] = $value;

        return $this;
    }

    /**
     * Determines whether a metadata entry is set under the given key.
     *
     * @param string $key The metadata key to check.
     *
     * @return bool
     */
    public function hasMeta(string $key): bool
    {
        return array_key_exists($key, $this->meta);
    }

    /**
     * Removes a metadata entry, if it is set.
     *
     * @param string $key The metadata key to remove.
     *
     * @return self
     */
    public function withoutMeta(string $key): self
    {
        if ($this->hasMeta($key)) {
            unset($this->meta[$key]);
        }

        return $this;
    }

    /**
     * Sets a result property, replacing any existing value for the same key.
     *
     * @param string $key The property key to set.
     * @param mixed $value The value to associate with the key.
     *
     * @return self
     */
    public function withProperty(string $key, mixed $value): self
    {
        $this->properties[$key] = $value;

        return $this;
    }

    /**
     * Determines whether a property is set under the given key.
     *
     * @param string $key The property key to check.
     *
     * @return bool
     */
    public function hasProperty(string $key): bool
    {
        return array_key_exists($key, $this->properties);
    }

    /**
     * Removes a property, if it is set.
     *
     * @param string $key The property key to remove.
     *
     * @return self
     */
    public function withoutProperty(string $key): self
    {
        if ($this->hasProperty($key)) {
            unset($this->properties[$key]);
        }

        return $this;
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
        if (!empty($this->meta)) {
            $required['_meta'] = $this->meta;
        }

        return array_merge($required, $this->properties);
    }
}
