<?php

namespace Alcedo\Rml\McpServer;

use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Contract\Model;
use Alcedo\Rml\McpServer\Contract\Transport;
use Alcedo\Rml\McpServer\Model\CacheTrait;
use Alcedo\Rml\JsonRpc\Server as RpcServer;
use JsonSerializable;

readonly class Server implements Model, JsonSerializable
{
    use CacheTrait;

    public function __construct(
        private string $name,
        private string $serverVersion,
        private array $supportedVersions = [],
        private array $capabilities = [],
        private string $instructions = '',
        protected int $ttlMs = 0,
        protected string $cacheScope = 'public',
    ) {
        // ...
    }

    public function jsonSerialize(): mixed
    {
        $return = array_filter(
            array_merge(['_meta' => $this->meta()], $this->properties()),
            fn ($el) => !empty($el)
        );

        if (!array_key_exists('ttlMs', $return) && array_key_exists('cacheScope', $return)) {
            unset($return['cacheScope']);
        }

        return $return;
    }

    public function supportsVersion(string $version): bool
    {
        return in_array($version, $this->supportedVersions);
    }

    public function supportedVersions(): array
    {
        return $this->supportedVersions;
    }

    public function capabilities(): array
    {
        return $this->capabilities;
    }

    public function instructions(): string
    {
        return $this->instructions;
    }

    public function serverName(): string
    {
        return $this->name;
    }

    public function serverVersion(): string
    {
        return $this->serverVersion;
    }

    public function properties(): array
    {
        return [
            'supportedVersions' => $this->supportedVersions(),
            'capabilities' => $this->capabilities(),
            'instructions' => $this->instructions(),
            'ttlMs' => $this->ttlMs(),
            'cacheScope' => $this->cacheScope(),
        ];
    }

    public function meta(): array
    {
        return [
            'io.modelcontextprotocol/serverInfo' => [
                'name' => $this->serverName(),
                'version' => $this->serverVersion(),
            ],
        ];
    }

    public function serve(RpcServer $rpcServer, Transport $transport): BatchResponse|Response
    {
        $transport->validateInput();
        $rpcRequest = $transport->read();
        $transport->validatePreExecution($rpcRequest);
        $rpcResponse = $rpcServer->execute($rpcRequest);
        $transport->validatePostExecution($rpcResponse);
        if (!$rpcResponse->isNotification()) {
            $transport->write($rpcResponse);
        }

        return $rpcResponse;
    }
}
