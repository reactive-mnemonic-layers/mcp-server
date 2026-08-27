<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Contract\Model;
use JsonSerializable;

/**
 * Describes an MCP server: its identity, the protocol versions and
 * capabilities it supports, and optional usage instructions, as defined
 * by the MCP specification.
 */
class Server implements Model, JsonSerializable
{
    use CacheTrait;

    /**
     * Constructor method.
     *
     * @param string $name The server's name.
     * @param string $serverVersion The server's version.
     * @param string[] $supportedVersions The MCP protocol versions supported by the server.
     * @param array $capabilities The MCP capabilities advertised by the server.
     * @param string $instructions Human-readable instructions on how to use the server.
     * @param int $ttlMs The time, in milliseconds, that the response may be cached for.
     * @param string $cacheScope The scope the cached response applies to, e.g. "public" or "private".
     */
    public function __construct(
        private readonly string $name,
        private readonly string $serverVersion,
        private array $supportedVersions = [],
        private array $capabilities = [],
        private readonly string $instructions = '',
        protected readonly int $ttlMs = 0,
        protected readonly string $cacheScope = 'public',
    ) {
        // ...
    }

    /**
     * Serializes the server into its MCP wire representation, omitting unset fields.
     *
     * @return mixed
     */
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

    /**
     * @param string $version The MCP protocol version to check.
     *
     * @return bool Whether the given protocol version is supported by the server.
     */
    public function supportsVersion(string $version): bool
    {
        return in_array($version, $this->supportedVersions);
    }

    /**
     * @return string[] The MCP protocol versions supported by the server.
     */
    public function supportedVersions(): array
    {
        return $this->supportedVersions;
    }

    public function addSupportedVersion(string $version): void
    {
        if (!$this->supportsVersion($version)) {
            $this->supportedVersions[] = $version;
        }
    }

    public function addCapability(string $name, array $capabilities): void
    {
        $this->capabilities[$name] = $capabilities;
    }

    /**
     * @return array The MCP capabilities advertised by the server.
     */
    public function capabilities(): array
    {
        return $this->capabilities;
    }

    /**
     * @return string Human-readable instructions on how to use the server.
     */
    public function instructions(): string
    {
        return $this->instructions;
    }

    /**
     * @return string The server's name.
     */
    public function serverName(): string
    {
        return $this->name;
    }

    /**
     * @return string The server's version.
     */
    public function serverVersion(): string
    {
        return $this->serverVersion;
    }

    /**
     * @return array
     */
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

    /**
     * @return array
     */
    public function meta(): array
    {
        return [
            'io.modelcontextprotocol/serverInfo' => [
                'name' => $this->serverName(),
                'version' => $this->serverVersion(),
            ],
        ];
    }
}
