<?php

namespace Alcedo\Rml\McpServer\Model;

trait MultiRoundTripRequestTrait
{
    protected string $requestState = '';

    protected array $inputResponses = [];

    public function getRequestState(): string
    {
        return $this->requestState;
    }

    public function setRequestState(string $requestState): void
    {
        $this->requestState = $requestState;
    }

    public function getInputResponse(): array
    {
        return $this->inputResponses;
    }

    public function setInputResponse(array $inputResponses): void
    {
        $this->inputResponses = $inputResponses;
    }
}
