<?php

namespace Alcedo\Rml\McpServer\Prompt;

use InvalidArgumentException;
use JsonSerializable;

/**
 * An argument accepted by a prompt template, as defined by the MCP
 * specification.
 *
 * The constructor validates that the name is non-empty.
 */
readonly class PromptArgument implements JsonSerializable
{
    public function __construct(
        private string $name,
        private ?string $title = null,
        private ?string $description = null,
        private bool $required = false
    ) {
        $this->validateName($this->name);
    }

    private function validateName(string $name): void
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Prompt argument name must not be empty');
        }
    }

    public function jsonSerialize(): array
    {
        $return = ['name' => $this->name];
        if ($this->title !== null) {
            $return['title'] = $this->title;
        }
        if ($this->description !== null) {
            $return['description'] = $this->description;
        }
        if ($this->required) {
            $return['required'] = true;
        }

        return $return;
    }
}
