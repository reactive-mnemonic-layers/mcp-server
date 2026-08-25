<?php

namespace Alcedo\Rml\McpServer\Model;

trait ServerAwareTrait
{
    protected ?Server $server = null;

    public function setServer(Server $server): void
    {
        $this->server = $server;
    }

    public function getServer(): ?Server
    {
        return $this->server;
    }

    public function assertServerIsSame(Server $server): void
    {
        if ($this->server?->serverName() !== $server->serverName()) {
            throw new \InvalidArgumentException('Servers have different names');
        }

        if ($this->server?->serverVersion() !== $server->serverVersion()) {
            throw new \InvalidArgumentException('Servers have different versions');
        }
    }
}
