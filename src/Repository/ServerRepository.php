<?php

namespace Alcedo\Rml\McpServer\Repository;

use Alcedo\Rml\McpServer\Model\Server;

interface ServerRepository
{
    public function findByName(string $name, string $version = ''): ?Server;

    public function getDefault(): Server;
}
