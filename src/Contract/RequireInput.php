<?php

namespace Alcedo\Rml\McpServer\Contract;

interface RequireInput
{
    public function setInputResponse(array $inputResponses): void;

    public function setRequestState(string $requestState): void;
}
