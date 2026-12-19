<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Contract\Model;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\RateLimit\RateLimitConfig;
use Alcedo\Rml\McpServer\Utility\CacheTrait;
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
     * @param string $instructions Human-readable instructions on how to use the server.
     * @param int $ttlMs The time, in milliseconds, that the response may be cached for.
     * @param string $cacheScope The scope the cached response applies to, "public" or "private".
     * @param string[] $supportedVersions The MCP protocol versions supported by the server.
     * @param \stdClass[] $capabilities The MCP capabilities advertised by the server.
     * @param RateLimitConfig|null $defaultRateLimit The rate limit applied to a "tools/call"
     *                                                 invocation whose tool declares none of its
     *                                                 own, via {@see \Alcedo\Rml\McpServer\RateLimit\RateLimitGuard}.
     *                                                 Never part of the server's wire
     *                                                 representation (see {@see self::jsonSerialize()}):
     *                                                 it is server-side enforcement
     *                                                 configuration, not an MCP protocol field.
     *
     * @throws ValidationException If $ttlMs is negative or $cacheScope is not "public" or "private".
     */
    public function __construct(
        private readonly string $name,
        private readonly string $serverVersion,
        private readonly string $instructions = '',
        int $ttlMs = 0,
        string $cacheScope = 'public',
        private array $supportedVersions = [],
        private array $capabilities = [],
        private readonly ?RateLimitConfig $defaultRateLimit = null,
    ) {
        $this->initCache($ttlMs, $cacheScope);
    }

    /**
     * Serializes the server into its MCP wire representation, omitting unset fields.
     *
     * @return mixed
     */
    public function jsonSerialize(): mixed
    {
        return array_merge(['_meta' => $this->meta()], $this->properties());
    }

    /**
     * @param string $version The MCP protocol version to check.
     *
     * @return bool Whether the given protocol version is supported by the server.
     */
    public function supportsVersion(string $version): bool
    {
        return in_array($version, $this->supportedVersions, true);
    }

    /**
     * @return string[] The MCP protocol versions supported by the server.
     */
    public function supportedVersions(): array
    {
        return $this->supportedVersions;
    }

    /**
     * Adds a protocol version to the set the server supports, unless it is
     * already present.
     *
     * @param string $version The MCP protocol version to add.
     *
     * @return void
     */
    public function addSupportedVersion(string $version): void
    {
        if (!$this->supportsVersion($version)) {
            $this->supportedVersions[] = $version;
        }
    }

    /**
     * Advertises the capabilities of an MCP primitive under its name,
     * replacing any capabilities previously stored under that name.
     *
     * @param string $name The primitive's name, e.g. "tools" or "prompts".
     * @param \stdClass $capabilities The capability flags to advertise for that primitive.
     *
     * @return void
     */
    public function addCapability(string $name, \stdClass $capabilities): void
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
     * @return RateLimitConfig|null The rate limit applied to a "tools/call" invocation
     *                              whose tool declares none of its own, or null when no
     *                              server-wide default is configured (rate limiting then
     *                              applies only where a tool declares its own limit).
     */
    public function defaultRateLimit(): ?RateLimitConfig
    {
        return $this->defaultRateLimit;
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
     * The server's fields as sent to the client. The capabilities, and each of them, must
     * be JSON objects even when empty, where a PHP array would be encoded as `[]`.
     *
     * @return array
     */
    public function properties(): array
    {
        $capabilities = array_map(
            static fn (mixed $flags): mixed => $flags === [] ? new \stdClass() : $flags,
            $this->capabilities()
        );

        return [
            'supportedVersions' => $this->supportedVersions(),
            'capabilities' => (object) $capabilities,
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
