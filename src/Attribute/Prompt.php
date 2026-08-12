<?php

namespace Alcedo\Rml\McpServer\Attribute;

use Alcedo\Rml\McpServer\Icon;
use Alcedo\Rml\McpServer\Prompt\PromptArgument;
use Attribute;
use InvalidArgumentException;

/**
 * Declares a method as an MCP prompt, as defined by the MCP specification.
 *
 * The constructor validates that the name matches the pattern expected by
 * function-calling APIs, that every argument is a PromptArgument instance,
 * and that every icon is an Icon instance.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Prompt
{
    public function __construct(
        public string $name,
        public ?string $title = null,
        public ?string $description = null,
        public array $arguments = [],
        public array $icons = []
    ) {
        $this->validateName($this->name);
        $this->validateArguments($this->arguments);
        $this->validateIcons($this->icons);
    }

    private function validateName(string $name): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            throw new InvalidArgumentException('Invalid prompt name');
        }
    }

    private function validateArguments(array $arguments): void
    {
        foreach ($arguments as $argument) {
            if (!$argument instanceof PromptArgument) {
                throw new InvalidArgumentException('Every argument must be an instance of ' . PromptArgument::class);
            }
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
