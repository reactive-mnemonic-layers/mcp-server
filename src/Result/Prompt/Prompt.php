<?php

namespace Alcedo\Rml\McpServer\Result\Prompt;

use Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest;
use Alcedo\Rml\McpServer\Contract\ProvideMeta;
use Alcedo\Rml\McpServer\Contract\RequireMeta;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Model\MetaAwareTrait;
use Alcedo\Rml\McpServer\Model\MultiRoundTripRequestTrait;
use Alcedo\Rml\McpServer\Model\RequestMetaAwareTrait;
use Alcedo\Rml\McpServer\Model\ReservedMetaTrait;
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
class Prompt implements JsonSerializable, MultiRoundTripRequest, ProvideMeta, RequireMeta
{
    use MultiRoundTripRequestTrait;
    use MetaAwareTrait;
    use RequestMetaAwareTrait;
    use ReservedMetaTrait;

    /**
     * Constructor method.
     *
     * @param string $name The prompt's programmatic identifier, exposed to the client.
     * @param string|null $title A human-readable display name for the prompt.
     * @param string|null $description A human-readable description of what the prompt does.
     * @param PromptArgument[] $arguments The arguments the prompt template accepts.
     * @param Icon[] $icons Icons representing the prompt.
     * @param array $meta The prompt's own `_meta` bag: included in the serialized output when
     *                     non-empty, and contributed to a "prompts/get" result via {@see self::getMeta()}.
     *                     Kept separate from the request's `_meta`, received via {@see self::setMeta()}.
     *                     The `com.alcedo-rml/` reserved namespace (see {@see ReservedMetaTrait}) is
     *                     stripped here, once, before it is ever stored -- so neither consumer of
     *                     this value (this class's own {@see self::jsonSerialize()}, feeding
     *                     "prompts/list," and {@see self::getMeta()}, feeding "prompts/get" via
     *                     {@see \Alcedo\Rml\McpServer\Procedures\PromptsProcedure}'s own, separate
     *                     filtering) can expose a forged entry under a key this package owns the
     *                     meaning of, the way "prompts/list" alone previously could.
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
        array $meta = [],
        public array $messages = [],
        public array $additionalProperties = [],
    ) {
        $this->validateName($this->name);
        $this->validateArguments($this->arguments);
        $this->validateIcons($this->icons);
        $this->meta = self::withoutReservedMetaKeys($meta);
    }

    /**
     * Builds every message's content from the template and the given arguments.
     *
     * @param array $arguments The arguments substituted into each message's template.
     * @param Annotations|null $annotations Annotations to use for every message instead of the
     *                                      ones it was constructed with, when given.
     *
     * @return void
     *
     * @throws ValidationException If a required argument is missing.
     */
    public function buildPromptMessages(array $arguments, ?Annotations $annotations = null): void
    {
        if (!$this->messages) {
            return;
        }

        $missing = $this->missingRequiredArgument($arguments);
        if ($missing !== null) {
            throw new ValidationException('Argument "'.$missing.'" is required.');
        }

        foreach ($this->messages as $message) {
            $message->buildPromptMessage($arguments, $annotations);
        }
    }

    /**
     * The first declared required argument missing from $arguments, or null. A
     * prompt that supplies defaults, or defines "required" differently, overrides this
     * -- it is also what {@see \Alcedo\Rml\McpServer\Procedures\PromptsProcedure}
     * checks before building, so both agree. Like buildPromptMessages(), a prompt
     * with no messages requires nothing yet.
     *
     * @param array $arguments The arguments the client supplied.
     *
     * @return string|null The missing argument's name.
     */
    public function missingRequiredArgument(array $arguments): ?string
    {
        if (!$this->messages) {
            return null;
        }

        foreach ($this->arguments as $argument) {
            if ($argument->required && !array_key_exists($argument->name, $arguments)) {
                return $argument->name;
            }
        }

        return null;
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
            $return['_meta'] = $this->meta;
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
