<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Model\Server;
use PHPUnit\Framework\TestCase;

class ServerTest extends TestCase
{
    public function testJsonSerializeOmitsEmptyFields(): void
    {
        $server = new Server('test-server', '1.0.0');

        self::assertSame([
            '_meta' => [
                'io.modelcontextprotocol/serverInfo' => [
                    'name' => 'test-server',
                    'version' => '1.0.0',
                ],
            ],
            'cacheScope' => 'public',
        ], $server->jsonSerialize());
    }

    public function testJsonSerializeIncludesGivenFields(): void
    {
        $server = new Server(
            serverName: 'test-server',
            serverVersion: '1.0.0',
            supportedVersions: ['2026-01-01', '2026-06-01'],
            capabilities: ['tools' => ['listChanged' => true]],
            instructions: 'Call the tools listed under capabilities.',
            ttlMs: 60000,
            cacheScope: 'private',
        );

        self::assertSame([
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
        ], $server->jsonSerialize());
    }

    public function testJsonSerializeOmitsEmptyCacheScope(): void
    {
        $server = new Server('test-server', '1.0.0', cacheScope: '');

        self::assertSame([
            '_meta' => [
                'io.modelcontextprotocol/serverInfo' => [
                    'name' => 'test-server',
                    'version' => '1.0.0',
                ],
            ],
        ], $server->jsonSerialize());
    }
}
