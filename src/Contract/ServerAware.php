<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Model\Server;

interface ServerAware
{
    public function setServer(Server $server): void;

    public function getServer(): ?Server;
}
