<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Repository\ServerRepository;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Exception\ProtocolVersionException;

readonly class ServerDiscover
{
    public function __construct(private ServerRepository $serverRepository)
    {
        // ...
    }

    /**
     * @param string $name
     * @param string $protocolVersion
     * @param array $clientInfo
     *
     * @return Server
     *
     * @throws ProtocolVersionException
     */
    public function __invoke(string $name, string $protocolVersion, array $clientInfo)
    {
        $server = $this->serverRepository->findByName($name);
        if (!$server) {
            throw new \InvalidArgumentException('Server with name "'. $name .'" not found', 404);
        }
        if (!$server->supportsVersion($protocolVersion)) {
            throw ProtocolVersionException::withProtocolVersions(
                $server->supportedVersions(),
                $protocolVersion
            );
        }

        return $server;
    }
}
