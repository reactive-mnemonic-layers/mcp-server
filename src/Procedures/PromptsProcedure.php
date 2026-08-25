<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Model\Server;

class PromptsProcedure implements McpProcedure
{
    public function getProceduresMap(Server $server): array
    {
        return [];
    }
}
