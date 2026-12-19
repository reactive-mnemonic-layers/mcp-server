<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\RateLimit\RateLimitConfig;
use PHPUnit\Framework\TestCase;

class ServerTest extends TestCase
{
    public function testJsonSerializeIncludesEveryPropertyWithItsDefaults(): void
    {
        $server = new Server('test-server', '1.0.0');

        self::assertEquals([
            '_meta' => [
                'io.modelcontextprotocol/serverInfo' => [
                    'name' => 'test-server',
                    'version' => '1.0.0',
                ],
            ],
            'supportedVersions' => [],
            'capabilities' => new \stdClass(),
            'instructions' => '',
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $server->jsonSerialize());
    }

    public function testJsonSerializeIncludesGivenFields(): void
    {
        $server = new Server(
            name: 'test-server',
            serverVersion: '1.0.0',
            supportedVersions: ['2026-01-01', '2026-06-01'],
            capabilities: ['tools' => ['listChanged' => true]],
            instructions: 'Call the tools listed under capabilities.',
            ttlMs: 60000,
            cacheScope: 'private',
        );

        self::assertJsonStringEqualsJsonString(json_encode([
            'supportedVersions' => ['2026-01-01', '2026-06-01'],
            'capabilities' => ['tools' => ['listChanged' => true]],
            '_meta' => [
                'io.modelcontextprotocol/serverInfo' => [
                    'name' => 'test-server',
                    'version' => '1.0.0',
                ],
            ],
            'instructions' => 'Call the tools listed under capabilities.',
            'ttlMs' => 60000,
            'cacheScope' => 'private',
        ]), json_encode($server));
    }

    public function testCapabilitiesAreEncodedAsObjectsWhenEmpty(): void
    {
        $encode = static fn (array $capabilities): string => json_encode(
            (new Server('test-server', '1.0.0', capabilities: $capabilities))->properties()['capabilities']
        );

        self::assertSame('{}', $encode([]));
        self::assertSame('{"tools":{}}', $encode(['tools' => new \stdClass()]));
        self::assertSame('{"tools":{},"prompts":{"listChanged":true}}', $encode([
            'tools' => [],
            'prompts' => ['listChanged' => true],
        ]));
    }

    public function testRejectsAnEmptyCacheScope(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache scope: must be "public" or "private"');

        new Server('test-server', '1.0.0', cacheScope: '');
    }

    public function testRejectsANegativeTtl(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache ttlMs: must be zero or positive');

        new Server('test-server', '1.0.0', ttlMs: -1);
    }

    public function testAddSupportedVersionIsIdempotent(): void
    {
        $server = new Server('test-server', '1.0.0');

        $server->addSupportedVersion('2026-06-01');
        $server->addSupportedVersion('2026-06-01');

        self::assertSame(['2026-06-01'], $server->supportedVersions());
        self::assertTrue($server->supportsVersion('2026-06-01'));
    }

    public function testAddCapabilityStoresTheCapabilityUnderItsName(): void
    {
        $capabilities = new \stdClass();
        $capabilities->listChanged = true;
        $server = new Server('test-server', '1.0.0');
        $server->addCapability('tools', $capabilities);

        self::assertSame(['tools' => $capabilities], $server->capabilities());
    }

    public function testDefaultRateLimitDefaultsToNull(): void
    {
        $server = new Server('test-server', '1.0.0');

        self::assertNull($server->defaultRateLimit());
    }

    public function testDefaultRateLimitReturnsTheGivenConfig(): void
    {
        $rateLimit = new RateLimitConfig(10, 60);
        $server = new Server('test-server', '1.0.0', defaultRateLimit: $rateLimit);

        self::assertSame($rateLimit, $server->defaultRateLimit());
    }

    public function testDefaultRateLimitIsNeverPartOfTheWireRepresentation(): void
    {
        $server = new Server('test-server', '1.0.0', defaultRateLimit: new RateLimitConfig(10, 60));

        self::assertArrayNotHasKey('defaultRateLimit', $server->jsonSerialize());
        self::assertArrayNotHasKey('rateLimit', $server->jsonSerialize());
    }
}
