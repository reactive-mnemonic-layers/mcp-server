<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\JsonRpc\Factory\ErrorFactory;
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
     * @param array $_meta
     *
     * @return Server
     *
     * @throws ProtocolVersionException
     * @throws ErrorException
     */
    public function __invoke(array $_meta)
    {
        $name = 'server-discover';
        $params = $this->transformMeta($_meta);
        $server = $this->serverRepository->findByName($name);
        if (!$server) {
            throw new \InvalidArgumentException('Server with name "'. $name .'" not found', 404);
        }
        if (!$server->supportsVersion($params['protocolVersion'])) {
            throw ProtocolVersionException::withProtocolVersions(
                $server->supportedVersions(),
                $params['protocolVersion']
            );
        }

        return $server;
    }

    private function transformMeta(array $meta): array
    {
        if (!array_key_exists('io.modelcontextprotocol/protocolVersion', $meta)) {
            throw ErrorException::fromErrorCode(ErrorCodes::INVALID_PARAMS);
        }

        return [
            'protocolVersion' => $meta['io.modelcontextprotocol/protocolVersion'],
            'clientInfo' => $meta['io.modelcontextprotocol/clientInfo'] ?? [],
        ];
    }
}
