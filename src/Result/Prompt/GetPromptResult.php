<?php

namespace Alcedo\Rml\McpServer\Result\Prompt;

use Alcedo\Rml\McpServer\Result\Result;

readonly class GetPromptResult extends Result
{
    public function __construct(
        string $resultType,
        private array $promptMessages,
        private ?string $description = null,
        array $meta = [],
        private array $additionalProperties = []
    ) {
        $this->validatePromptMessages();
        parent::__construct($resultType, $meta);
    }

    public function properties(): array
    {
        $return = [
            'messages' => $this->promptMessages,
        ];

        if ($this->description) {
            $return['description'] = $this->description;
        }

        return array_merge($return, $this->additionalProperties);
    }

    private function validatePromptMessages(): void
    {
        foreach ($this->promptMessages as $promptMessage) {
            if (!$promptMessage instanceof PromptMessage) {
                throw new \InvalidArgumentException('Invalid prompt message');
            }
        }
    }
}
