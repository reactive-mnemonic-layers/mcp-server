<?php

namespace Alcedo\Rml\McpServer\Result\Prompt;

use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Role;
use JsonSerializable;

/**
 * A single message forming part of a prompt, as defined by the MCP
 * specification.
 */
readonly class PromptMessage implements JsonSerializable
{
    /**
     * Constructor method.
     *
     * @param Role $role The message's sender.
     * @param ContentBlock $content The message's content.
     */
    public function __construct(
        private Role $role,
        private ContentBlock $content
    ) {
        // ...
    }

    /**
     * Serializes the message into its MCP wire representation.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        return [
            'role' => $this->role->value,
            'content' => $this->content,
        ];
    }
}
