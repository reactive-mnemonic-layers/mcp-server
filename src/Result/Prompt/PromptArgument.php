<?php

namespace Alcedo\Rml\McpServer\Result\Prompt;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use JsonSerializable;

/**
 * An argument accepted by a prompt template, as defined by the MCP
 * specification.
 *
 * The constructor validates that the name is non-empty.
 *
 * @todo Add validators
 */
readonly class PromptArgument implements JsonSerializable
{
    /**
     * Constructor method.
     *
     * @param string $name The argument's programmatic identifier.
     * @param string|null $title A human-readable display name for the argument.
     * @param string|null $description A human-readable description of the argument.
     * @param bool $required Whether the argument must be supplied when the prompt is requested.
     *
     * @throws ValidationException If the name is empty.
     */
    public function __construct(
        public string $name,
        public ?string $title = null,
        public ?string $description = null,
        public bool $required = false
    ) {
        $this->validateName($this->name);
    }

    /**
     * Validates that the name is not empty.
     *
     * @param string $name The name to validate.
     *
     * @return void
     *
     * @throws ValidationException If the name is empty.
     */
    private function validateName(string $name): void
    {
        if (trim($name) === '') {
            throw new ValidationException('Prompt argument name must not be empty');
        }
    }

    /**
     * Serializes the argument into its MCP wire representation, omitting unset optional fields.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $return = ['name' => $this->name];
        if ($this->title !== null) {
            $return['title'] = $this->title;
        }
        if ($this->description !== null) {
            $return['description'] = $this->description;
        }
        $return['required'] = $this->required;

        return $return;
    }
}
