<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Validator\NameValidator;

/**
 * Identifies a prompt whose argument is being completed, as part of a
 * "completion/complete" request, as defined by the MCP specification.
 */
final readonly class PromptReference implements \JsonSerializable
{
    /**
     * Constructor method.
     *
     * @param string $name The referenced prompt's programmatic identifier.
     * @param string|null $title A human-readable display name for the referenced prompt.
     *
     * @throws ValidationException If the name is invalid.
     */
    public function __construct(public string $name, public ?string $title = null)
    {
        (new NameValidator())->validate($this->name, 'prompt name');
    }

    /**
     * Builds a reference from the wire representation of a "completion/complete"
     * request's `ref` parameter.
     *
     * @param array $data The decoded `ref` parameter.
     *
     * @return self
     *
     * @throws ValidationException If the name is invalid, or a member has the wrong type.
     */
    public static function fromArray(array $data): self
    {
        if (!is_string($data['name'] ?? '') || !is_string($data['title'] ?? '')) {
            throw new ValidationException('Prompt reference name and title must be strings');
        }

        return new self($data['name'] ?? '', $data['title'] ?? null);
    }

    /**
     * Serializes the reference into its MCP wire representation, omitting `title`
     * when unset.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $return = ['type' => 'ref/prompt', 'name' => $this->name];
        if ($this->title !== null) {
            $return['title'] = $this->title;
        }

        return $return;
    }
}
