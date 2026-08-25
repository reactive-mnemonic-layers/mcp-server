<?php

namespace Alcedo\Rml\Contract;

use Alcedo\Rml\McpServer\Server;

interface McpProcedure
{
    public function getProceduresMap(Server $server): array;
}
