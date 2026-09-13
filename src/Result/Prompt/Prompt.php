<?php

namespace Alcedo\Rml\McpServer\Result\Prompt;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Content\ContentTypes;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Role;
use JsonSerializable;

/**
 * A prompt exposed by the server, as defined by the MCP specification: a
 * named, optionally titled and described template that accepts a set of
 * arguments and can be advertised with icons.
 *
 * The constructor validates that the name matches the pattern expected by
 * function-calling APIs, that every argument is a {@see PromptArgument}
 * instance, and that every icon is an {@see Icon} instance.
 */
readonly class Prompt implements JsonSerializable
{
    /**
     * Constructor method.
     *
     * @param string $name The prompt's programmatic identifier, exposed to the client.
     * @param string|null $title A human-readable display name for the prompt.
     * @param string|null $description A human-readable description of what the prompt does.
     * @param PromptArgument[] $arguments The arguments the prompt template accepts.
     * @param Icon[] $icons Icons representing the prompt.
     * @param array $meta The prompt's `_meta` bag, included in the serialized output when non-empty.
     * @param array $additionalProperties
     * @param PromptMessage[] $messages
     *
     * @throws ValidationException If the name is invalid, an argument is not a PromptArgument
     *                                  instance, or an icon is not an Icon instance.
     */
    public function __construct(
        public string $name,
        public ?string $title = null,
        public ?string $description = null,
        public array $arguments = [],
        public array $icons = [],
        public array $meta = [],
        public array $messages = [],
        public array $additionalProperties = [],
    ) {
        $this->validateName($this->name);
        $this->validateArguments($this->arguments);
        $this->validateIcons($this->icons);
    }

    public function buildPromptMessages(array $arguments, Role $role = Role::User, ?Annotations $annotations = null): void
    {
        if (!$this->messages) {
            return;
        }

        foreach ($this->arguments as $argument) {
            if (!array_key_exists($argument->name, $arguments) && $argument->required) {
                throw new ValidationException('Argument "'.$argument->name.'" is required.');
            }
        }

        foreach ($this->messages as $message) {
            $message->buildPromptMessage($arguments, $role, $annotations);
        }
    }

    /**
     * Serializes the prompt into its MCP wire representation, omitting unset optional fields.
     *
     * @return array
     */
    public function jsonSerialize(): mixed
    {
        $return = [
            'name' => $this->name,
        ];
        if ($this->title) {
            $return['title'] = $this->title;
        }
        if ($this->description) {
            $return['description'] = $this->description;
        }
        if ($this->arguments) {
            $return['arguments'] = $this->arguments;
        }
        if ($this->icons) {
            $return['icons'] = $this->icons;
        }
        if ($this->meta) {
            $return['meta'] = $this->meta;
        }

        return $return;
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
            throw new ValidationException('Invalid prompt name');
        }
    }

    /**
     * Validates that every argument is a PromptArgument instance.
     *
     * @param PromptArgument[] $arguments The arguments to validate.
     *
     * @return void
     *
     * @throws ValidationException If an argument is not a PromptArgument instance.
     */
    private function validateArguments(array $arguments): void
    {
        foreach ($arguments as $argument) {
            if (!$argument instanceof PromptArgument) {
                throw new ValidationException('Every argument must be an instance of ' . PromptArgument::class);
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
     * @throws ValidationException If an icon is not an Icon instance.
     */
    private function validateIcons(array $icons): void
    {
        foreach ($icons as $icon) {
            if (!$icon instanceof Icon) {
                throw new ValidationException('Every icon must be an instance of ' . Icon::class);
            }
        }
    }
}
