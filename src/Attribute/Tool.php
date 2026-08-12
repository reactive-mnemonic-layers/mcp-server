<?php

namespace Alcedo\Rml\McpServer\Attribute;

use Alcedo\Rml\McpServer\Icon;
use Alcedo\Rml\McpServer\Tool\ToolAnnotations;
use Attribute;
use InvalidArgumentException;

/**
 * Declares a method as an MCP tool, as defined by the MCP specification.
 *
 * The constructor validates that the name matches the pattern expected by
 * function-calling APIs, that a given input/output schema is an object
 * schema, and that every icon is an Icon instance.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Tool
{
    public function __construct(
        public string $name,
        public ?string $title = null,
        public ?string $description = null,
        public array $inputSchema = ['type' => 'object'],
        public ?array $outputSchema = null,
        public ?ToolAnnotations $annotations = null,
        public array $icons = []
    ) {
        $this->validateName($this->name);
        $this->validateSchema($this->inputSchema);
        if ($this->outputSchema !== null) {
            $this->validateSchema($this->outputSchema);
        }
        $this->validateIcons($this->icons);
    }

    private function validateName(string $name): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            throw new InvalidArgumentException('Invalid tool name');
        }
    }

    private function validateSchema(array $schema): void
    {
        if ($schema !== [] && ($schema['type'] ?? null) !== 'object') {
            throw new InvalidArgumentException('Tool schema must be a JSON Schema object');
        }
    }

    private function validateIcons(array $icons): void
    {
        foreach ($icons as $icon) {
            if (!$icon instanceof Icon) {
                throw new InvalidArgumentException('Every icon must be an instance of ' . Icon::class);
            }
        }
    }
}
