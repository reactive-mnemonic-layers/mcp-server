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

    public function getInputResponses(): array
    {
        return $this->inputResponses;
    }

    public function setInputResponses(array $inputResponses): void
    {
        $this->inputResponses = $inputResponses;
    }
}
