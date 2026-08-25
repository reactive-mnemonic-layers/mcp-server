<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Model\Server;

/**
 * Interface for classes that need to be aware of the MCP server they are
 * currently operating for.
 */
interface ServerAware
{
    /**
     * @param Server $server The server to associate with this instance.
     *
     * @return void
     */
    public function setServer(Server $server): void;

    /**
     * @return Server|null The associated server, or null if none was set.
     */
    public function getServer(): ?Server;
}
