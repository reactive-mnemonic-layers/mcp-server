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
     * @param Annotations|null $annotations Default annotations for this message's content, used
     *                                      when {@see self::buildPromptMessage()} is not given an override.
     */
    public function __construct(
        private readonly Role $role,
        private readonly string $messageTemplate,
        private readonly ContentTypes $contentType = ContentTypes::TEXT,
        private readonly ?Annotations $annotations = null,
    ) {
        // ...
    }

    /**
     * Builds the message's content from its template and the given arguments.
     *
     * @param array $arguments The arguments substituted into the message template.
     * @param Annotations|null $annotations Annotations to use instead of the ones the message
     *                                      was constructed with, when given.
     *
     * @return void
     */
    public function buildPromptMessage(array $arguments, ?Annotations $annotations = null): void
    {
        $contentClass = $this->contentType->getClass();
        $this->content = call_user_func(
            [$contentClass, 'build'],
            $this->messageTemplate,
            $arguments,
            $annotations ?? $this->annotations
        );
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
