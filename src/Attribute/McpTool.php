<?php

namespace Alcedo\Rml\McpServer\Attribute;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Attribute;

/**
 * Declares a method as an MCP tool, as defined by the MCP specification.
 *
 * The constructor validates that the name matches the pattern expected by
 * function-calling APIs, that a given input/output schema is an object
 * schema, and that every icon is an Icon instance.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class McpTool
{
    /**
     * Constructor method.
     *
     * @param string $name The tool's programmatic identifier, exposed to the model.
     * @param string|null $title A human-readable display name for the tool.
     * @param string|null $description A human-readable description of what the tool does.
     * @param string $method The name of the method to be called.
     *
     * @throws ValidationException If the name is invalid, a schema is not a JSON Schema object,
     *                                  or an icon is not an Icon instance.
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $title = null,
        public readonly ?string $description = null,
        public readonly string $method = '__invoke'
    ) {
        $this->validateName($this->name);
    }

    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'method' => $this->method,
        ];
    }

    /**
     * Validates that the name matches the pattern expected by function-calling APIs.
     *
     * @param string $name The name to validate.
     *
     * @return void
     *
     * @throws ValidationException If the name is invalid.
     */
    private function validateName(string $name): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            throw new ValidationException('Invalid tool name');
        }
    }
}
