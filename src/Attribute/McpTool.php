<?php

namespace Alcedo\Rml\McpServer\Attribute;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Attribute;

/**
 * Declares a class as an MCP tool, as defined by the MCP specification.
 * The attribute is repeatable, so a single class may expose several tools,
 * each bound to one of its methods.
 *
 * The constructor validates that the name matches the pattern expected by
 * function-calling APIs.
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
     * @param string $method The name of the class method that implements the tool.
     *
     * @throws ValidationException If the name does not match the required pattern.
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $title = null,
        public readonly ?string $description = null,
        public readonly string $method = '__invoke'
    ) {
        $this->validateName($this->name);
    }

    /**
     * @return array The tool declaration as an associative array.
     */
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
