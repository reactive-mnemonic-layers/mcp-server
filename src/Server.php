<?php

namespace Alcedo\Rml\McpServer;

readonly class Server implements \JsonSerializable
{
    use CacheTrait;

    public function __construct(
        private string $serverName,
        private string $serverVersion,
        private array $supportedVersions = [],
        private array $capabilities = [],
        private string $instructions = '',
        int $ttlMs = 0,
        string $cacheScope = 'public',
    ) {
        $this->ttlMs = $ttlMs;
        $this->cacheScope = $cacheScope;
    }

    public function jsonSerialize(): mixed
    {
        return array_filter([
            'supportedVersions' => $this->supportedVersions(),
            'capabilities' => $this->capabilities(),
            '_meta' => [
                'io.modelcontextprotocol/serverInfo' => [
                    'name' => $this->serverName(),
                    'version' => $this->serverVersion(),
                ],
            ],
            'instructions' => $this->instructions(),
            'ttlMs' => $this->ttlMs(),
            'cacheScope' => $this->cacheScope(),
        ], fn ($el) => !empty($el));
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
        return $this->serverName;
    }

    public function serverVersion(): string
    {
        return $this->serverVersion;
    }
}
