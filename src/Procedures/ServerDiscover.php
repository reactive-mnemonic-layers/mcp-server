<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Exception\ProtocolVersionException;

readonly class ServerDiscover
{
    public function __construct(private Server $server)
    {
        // ...
    }

    /**
     * @param string $protocolVersion
     * @param array $clientInfo
     *
     * @return Server
     *
     * @throws ProtocolVersionException
     */
    public function __invoke(string $protocolVersion, array $clientInfo)
    {
        if (!$this->server->supportsVersion($protocolVersion)) {
            throw ProtocolVersionException::withProtocolVersions(
                $this->server->supportedVersions(),
                $protocolVersion
            );
        }

        return $this->server;
    }
}
