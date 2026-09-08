<?php

namespace Alcedo\Rml\McpServer\Result;

use Alcedo\Rml\McpServer\Model\Server;

readonly class ServerResult extends Result
{
    public function __construct(string $resultType, private Server $server)
    {
        parent::__construct($resultType, $this->server->meta());
    }

    public function properties(): array
    {
        return $this->server->properties();
    }
}
