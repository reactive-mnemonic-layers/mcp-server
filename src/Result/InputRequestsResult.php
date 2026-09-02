<?php

namespace Alcedo\Rml\McpServer\Result;

readonly class InputRequestsResult extends Result
{
    public function __construct(
        private array $inputRequests,
        private string $requestState
    ) {
        parent::__construct('input_required');
    }

    public function properties(): array
    {
        return array_merge($this->inputRequests, ['requestState' => $this->requestState]);
    }

    public function meta(): array
    {
        return [];
    }
}
