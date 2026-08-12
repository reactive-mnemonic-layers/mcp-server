<?php

namespace Alcedo\Rml\McpServer\Prompt;

use Alcedo\Rml\McpServer\Content\ContentBlock;
use Alcedo\Rml\McpServer\Role;
use JsonSerializable;

/**
 * A single message forming part of a prompt, as defined by the MCP
 * specification.
 */
readonly class PromptMessage implements JsonSerializable
{
    public function __construct(
        private Role $role,
        private ContentBlock $content
    ) {
        // ...
    }

    public function jsonSerialize(): array
    {
        return [
            'role' => $this->role->value,
            'content' => $this->content,
        ];
    }
}
