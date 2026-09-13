<?php

namespace Alcedo\Rml\McpServer\Result\Prompt;

use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Model\Content\ContentTypes;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
use Alcedo\Rml\McpServer\Role;

/**
 * A single message forming part of a prompt, as defined by the MCP
 * specification.
 */
class PromptMessage implements \JsonSerializable
{
    private ?ContentBlock $content = null;

    /**
     * Constructor method.
     *
     * @param Role $role The message's sender.
     * @param string $messageTemplate
     * @param ContentTypes $contentType
     */
    public function __construct(
        private readonly Role $role,
        private readonly string $messageTemplate,
        private readonly ContentTypes $contentType = ContentTypes::TEXT,
    ) {
        // ...
    }


    public function buildPromptMessage(array $arguments, Role $role = Role::User, ?Annotations $annotations = null): void
    {
        if ($this->role !== $role) {
            return;
        }

        $search = [];
        $replace = [];
        foreach ($arguments as $name => $argument) {
            $search[] = '{'.$name.'}';
            $replace[] = addslashes($argument);
        }
        $message = stripslashes(str_replace($search, $replace, $this->messageTemplate));

        $this->content = match ($this->contentType) {
            default => new TextContent($message, $annotations),
        };
    }

    public function jsonSerialize(): mixed
    {
        if ($this->content) {
            return [
                'role' => $this->role,
                'content' => $this->content,
            ];
        }

        return null;
    }
}
