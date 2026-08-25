<?php

namespace Alcedo\Rml\McpServer\Repository;

use Alcedo\Rml\McpServer\Model\Server;

/**
 * Interface for looking up MCP {@see Server} definitions.
 */
interface ServerRepository
{
    /**
     * @param string $name The server name to look up.
     * @param string $version The server version to look up, or empty to match any version.
     *
     * @return Server|null The matching server, or null if none was found.
     */
    public function findByName(string $name, string $version = ''): ?Server;

    /**
     * @return Server The server used when none is explicitly requested.
     */
    public function getDefault(): Server;
}
