<?php

namespace Alcedo\Rml\McpServer\Result\Tool;

use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Result\Result;

readonly class Tool extends Result
{
    public function __construct(
        string $resultType,
        private ContentBlock $content,
        private array|object|null $structuredContent = null,
        private bool $isError = false,
        private array $meta = []
    ) {
        parent::__construct($resultType);
    }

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

    public function meta(): array
    {
        return $this->meta;
    }
}
