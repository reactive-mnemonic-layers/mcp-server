<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Exception\ServerAssertingException;

/**
 * Default implementation of the {@see \Alcedo\Rml\McpServer\Contract\ServerAware}
 * contract, tracking the server an instance is currently operating for.
 */
trait ServerAwareTrait
{
    /**
     * @var Server|null The server this instance is currently operating for, or null if none was set.
     */
    protected ?Server $server = null;

    /**
     * @param Server $server The server to associate with this instance.
     *
     * @return void
     */
    public function setServer(Server $server): void
    {
        $this->server = $server;
    }

    /**
     * @return Server|null The associated server, or null if none was set.
     */
    public function getServer(): ?Server
    {
        return $this->server;
    }

    /**
     * Asserts that the given server identifies the same server (same name
     * and version) as the currently associated one.
     *
     * @param Server $server The server to compare against.
     *
     * @return void
     *
     * @throws ServerAssertingException If the servers have a different name or version.
     */
    public function assertServerIsSame(Server $server): void
    {
        if ($this->server?->serverName() !== $server->serverName()) {
            throw new ServerAssertingException('Servers have different names');
        }

        if ($this->server?->serverVersion() !== $server->serverVersion()) {
            throw new ServerAssertingException('Servers have different versions');
        }
    }
}
