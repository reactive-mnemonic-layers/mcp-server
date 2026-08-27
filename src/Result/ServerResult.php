<?php

namespace Alcedo\Rml\McpServer\Result;

use Alcedo\Rml\McpServer\Model\Server;

readonly class ServerResult extends Result
{
    public function __construct(string $resultType, private Server $server)
    {
        parent::__construct($resultType);
    }

    public function properties(): array
    {
        return $this->server->properties();
    }

    public function meta(): array
    {
        return $this->server->meta();
    }
}
