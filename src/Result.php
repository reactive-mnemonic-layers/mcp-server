<?php

namespace Alcedo\Rml\McpServer;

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
     * @param string $resultType
     * @param array $properties,
     * @param array $meta
     */
    public function __construct(
        private readonly string $resultType,
        private array $properties,
        private array $meta = []
    ) {
        // ...
    }

    public function withMeta(string $key, mixed $value): self
    {
        $this->meta[$key] = $value;

        return $this;
    }

    public function hasMeta(string $key): bool
    {
        return array_key_exists($key, $this->meta);
    }

    public function withoutMeta(string $key): self
    {
        if ($this->hasMeta($key)) {
            unset($this->meta[$key]);
        }

        return $this;
    }

    public function withProperty(string $key, mixed $value): self
    {
        $this->properties[$key] = $value;

        return $this;
    }

    public function hasProperty(string $key): bool
    {
        return array_key_exists($key, $this->properties);
    }

    public function withoutProperty(string $key): self
    {
        if ($this->hasProperty($key)) {
            unset($this->properties[$key]);
        }

        return $this;
    }

    public function jsonSerialize(): array
    {
        $required = ['resultType' => $this->resultType];
        if (!empty($this->meta)) {
            $required['_meta'] = $this->meta;
        }

        return array_merge($required, $this->properties);
    }
}
