<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Server;
use Exception\ProtocolVersionException;

readonly class ServerDiscover
{
    public function __construct(private Server $server)
    {
        // ...
    }

    public function __invoke(string $protocolVersion, array $clientInfo)
    {
        if (!$this->server->supportsVersion($protocolVersion)) {
            $message = 'The server does not support the version of the protocol. ' . PHP_EOL;
            $message .= 'The supported versions are: %s';

            throw new ProtocolVersionException(sprintf(
                $message,
                $protocolVersion,
                implode(', ', $this->server->supportedVersions())
            ));
        }

        return $this->server;
    }
}
