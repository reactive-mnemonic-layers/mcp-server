<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Model\Server;
use PHPUnit\Framework\TestCase;

class ServerTest extends TestCase
{
    public function testJsonSerializeIncludesEveryPropertyWithItsDefaults(): void
    {
        $server = new Server('test-server', '1.0.0');

        self::assertSame([
            '_meta' => [
                'io.modelcontextprotocol/serverInfo' => [
                    'name' => 'test-server',
                    'version' => '1.0.0',
                ],
            ],
            'supportedVersions' => [],
            'capabilities' => [],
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

    public function testJsonSerializeReflectsAnEmptyCacheScope(): void
    {
        $server = new Server('test-server', '1.0.0', cacheScope: '');

        self::assertSame([
            '_meta' => [
                'io.modelcontextprotocol/serverInfo' => [
                    'name' => 'test-server',
                    'version' => '1.0.0',
                ],
            ],
            'supportedVersions' => [],
            'capabilities' => [],
            'instructions' => '',
            'ttlMs' => 0,
            'cacheScope' => '',
        ], $server->jsonSerialize());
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
        $server = new Server('test-server', '1.0.0');

        $server->addCapability('tools', ['listChanged' => true]);

        self::assertSame(['tools' => ['listChanged' => true]], $server->capabilities());
    }
}
