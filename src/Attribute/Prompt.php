<?php

namespace Alcedo\Rml\McpServer\Attribute;

use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Model\Prompt\PromptArgument;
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
    /**
     * Constructor method.
     *
     * @param string $name The prompt's programmatic identifier, exposed to the client.
     * @param string|null $title A human-readable display name for the prompt.
     * @param string|null $description A human-readable description of what the prompt does.
     * @param PromptArgument[] $arguments The arguments the prompt template accepts.
     * @param Icon[] $icons Icons representing the prompt.
     *
     * @throws InvalidArgumentException If the name is invalid, an argument is not a PromptArgument
     *                                  instance, or an icon is not an Icon instance.
     */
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
            throw new InvalidArgumentException('Invalid prompt name');
        }
    }

    /**
     * Validates that every argument is a PromptArgument instance.
     *
     * @param PromptArgument[] $arguments The arguments to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If an argument is not a PromptArgument instance.
     */
    private function validateArguments(array $arguments): void
    {
        foreach ($arguments as $argument) {
            if (!$argument instanceof PromptArgument) {
                throw new InvalidArgumentException('Every argument must be an instance of ' . PromptArgument::class);
            }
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
}
