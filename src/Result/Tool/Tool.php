<?php

namespace Alcedo\Rml\McpServer\Result\Tool;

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
     * @param ContentBlock $content The tool's result rendered as a content block.
     * @param array|object|null $structuredContent The tool's structured output, when it returned a
     *                                             value that is not already a content block.
     * @param bool $isError Whether the call resulted in a tool-level error.
     * @param array $meta The result's `_meta` bag, included in the serialized output when non-empty.
     */
    public function __construct(
        string $resultType,
        private ContentBlock $content,
        private array|object|null $structuredContent = null,
        private bool $isError = false,
        array $meta = []
    ) {
        parent::__construct($resultType, $meta);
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
