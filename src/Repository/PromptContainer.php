<?php

namespace Alcedo\Rml\McpServer\Repository;

interface PromptContainer
{
    public function list(string $cursor = ''): array;
}
