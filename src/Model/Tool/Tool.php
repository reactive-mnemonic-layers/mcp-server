<?php

namespace Alcedo\Rml\McpServer\Model\Tool;

use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Model\ModelInterface;
use InvalidArgumentException;
use JsonSerializable;

/**
 * Definition for a tool the client can call, as defined by the MCP
 * specification.
 *
 * The constructor validates that the name matches the pattern expected by
 * function-calling APIs, that a given input/output schema is a JSON Schema
 * object, and that every icon is an Icon instance.
 */
readonly class Tool implements JsonSerializable, ModelInterface
{
    /**
     * Constructor method.
     *
     * @param string $name The tool's programmatic identifier, exposed to the model.
     * @param string|null $title A human-readable display name for the tool.
     * @param string|null $description A human-readable description of what the tool does.
     * @param array $inputSchema The JSON Schema describing the tool's expected arguments.
     * @param array|null $outputSchema The JSON Schema describing the tool's structured output, if any.
     * @param ToolAnnotations|null $annotations Additional, non-authoritative hints about the tool's behavior.
     * @param Icon[] $icons Icons representing the tool.
     * @param array $meta The tool's `_meta` bag, included in the serialized output when non-empty.
     *
     * @throws InvalidArgumentException If the name is invalid, a schema is not a JSON Schema object,
     *                                  or an icon is not an Icon instance.
     */
    public function __construct(
        private string $name,
        private ?string $title = null,
        private ?string $description = null,
        private array $inputSchema = ['type' => 'object'],
        private ?array $outputSchema = null,
        private ?ToolAnnotations $annotations = null,
        private array $icons = [],
        private array $meta = []
    ) {
        $this->validateName($this->name);
        $this->validateSchema($this->inputSchema);
        if ($this->outputSchema !== null) {
            $this->validateSchema($this->outputSchema);
        }
        $this->validateIcons($this->icons);
    }

    public static function fromArray(array $data): Tool
    {
        $icons = [];
        foreach ($data['icons'] ?? [] as $icon) {
            $icons[] = new Icon(...$icon);
        }
        return new Tool(
            $data['name'],
            $data['title'] ?? null,
            $data['description'] ?? null,
            $data['inputSchema'] ?? null,
            $data['outputSchema'] ?? null,
            $data['annotations'] ? new ToolAnnotations(...$data['annotations']) : null,
            $icons,
            $data['meta'] ?? []
        );
    }

    /**
     * Validates that the name matches the pattern expected by function-calling APIs.
     *
     * @param string $name The name to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the name is invalid.
     */
    private function validateName(string $name): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            throw new InvalidArgumentException('Invalid tool name');
        }
    }

    /**
     * Validates that a given, non-empty schema is a JSON Schema object.
     *
     * @param array $schema The schema to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the schema is not a JSON Schema object.
     */
    private function validateSchema(array $schema): void
    {
        if ($schema !== [] && ($schema['type'] ?? null) !== 'object') {
            throw new InvalidArgumentException('Tool schema must be a JSON Schema object');
        }
    }

    /**
     * Validates that every icon is an Icon instance.
     *
     * @param Icon[] $icons The icons to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If an icon is not an Icon instance.
     */
    private function validateIcons(array $icons): void
    {
        foreach ($icons as $icon) {
            if (!$icon instanceof Icon) {
                throw new InvalidArgumentException('Every icon must be an instance of ' . Icon::class);
            }
        }
    }

    /**
     * Serializes the tool into its MCP wire representation, omitting unset optional fields.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $return = array_merge(['_meta' => $this->meta()], $this->properties());
        if ($this->meta === []) {
            unset($return['_meta']);
        }

        return $return;
    }

    public function properties(): array
    {
        $return = ['name' => $this->name];
        if ($this->title !== null) {
            $return['title'] = $this->title;
        }
        if ($this->description !== null) {
            $return['description'] = $this->description;
        }
        $return['inputSchema'] = $this->inputSchema;
        if ($this->outputSchema !== null) {
            $return['outputSchema'] = $this->outputSchema;
        }
        if ($this->annotations !== null) {
            $return['annotations'] = $this->annotations;
        }
        if ($this->icons !== []) {
            $return['icons'] = $this->icons;
        }

        return $return;
    }

    public function meta(): array
    {
        return $this->meta;
    }
}
