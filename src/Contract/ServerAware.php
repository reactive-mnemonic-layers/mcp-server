<?php

namespace Alcedo\Rml\Contract\Contract;

use Alcedo\Rml\McpServer\Server;

interface ServerAware
{
    public function setServer(Server $server): void;

    public function getServer(): ?Server;
}
