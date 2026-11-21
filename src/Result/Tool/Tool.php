<?php

namespace Alcedo\Rml\McpServer\Result\Tool;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Result\Result;

/**
 * The result returned by the server for a "tools/call" request, as defined
 * by the MCP specification: the tool's content, its optional structured
 * output, and whether the call resulted in an error.
 */
readonly class Tool extends Result
{
    /**
     * Constructor method.
     *
     * @param string $resultType The result's type discriminator.
     * @param ContentBlock[] $content The tool's result, as the MCP specification requires
     *                                ("content" is always an array, even for a single block).
     * @param array|object|null $structuredContent The tool's structured output, when it returned a
     *                                             value that is not already a content block.
     * @param bool $isError Whether the call resulted in a tool-level error.
     * @param array $meta The result's `_meta` bag, included in the serialized output when non-empty.
     *
     * @throws ValidationException If an entry of $content is not a ContentBlock instance.
     */
    public function __construct(
        string $resultType,
        private array $content,
        private array|object|null $structuredContent = null,
        private bool $isError = false,
        array $meta = []
    ) {
        $this->validateContent();
        parent::__construct($resultType, $meta);
    }

    /**
     * Validates that every entry of the content is a ContentBlock instance.
     *
     * @return void
     *
     * @throws ValidationException If an entry is not a ContentBlock instance.
     */
    private function validateContent(): void
    {
        foreach ($this->content as $block) {
            if (!$block instanceof ContentBlock) {
                throw new ValidationException('Every content entry must be an instance of ' . ContentBlock::class);
            }
        }
    }

    /**
     * @return array The content and error flag, plus the structured content when present.
     */
    public function properties(): array
    {
        $return = [
            'content' => $this->content,
            'isError' => $this->isError,
        ];
        if ($this->structuredContent) {
            $return['structuredContent'] = $this->structuredContent;
        }

        return $return;
    }
}
