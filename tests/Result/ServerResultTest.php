<?php

namespace Alcedo\Rml\McpServer\Tests\Result;

use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Result\ServerResult;
use PHPUnit\Framework\TestCase;

class ServerResultTest extends TestCase
{
    public function testJsonSerializeExposesTheWrappedServerProperties(): void
    {
        $server = new Server(
            'test-server',
            '1.0.0',
            'Usage instructions',
            60000,
            'private',
            ['2026-07-28'],
            ['tools' => ['listChanged' => true]]
        );

        $result = new ServerResult('complete', $server);

        self::assertEquals([
            'resultType' => 'complete',
            '_meta' => [
                'io.modelcontextprotocol/serverInfo' => [
                    'name' => 'test-server',
                    'version' => '1.0.0',
                ],
            ],
            'supportedVersions' => ['2026-07-28'],
            'capabilities' => (object) ['tools' => ['listChanged' => true]],
            'instructions' => 'Usage instructions',
            'ttlMs' => 60000,
            'cacheScope' => 'private',
        ], $result->jsonSerialize());
    }

    public function testAServerWithoutCapabilitiesIsEncodedWithAnEmptyObject(): void
    {
        $result = new ServerResult('complete', new Server('test-server', '1.0.0'));

        self::assertStringContainsString('"capabilities":{}', json_encode($result));
    }

    public function testPropertiesReturnsTheWrappedServerProperties(): void
    {
        $server = new Server('test-server', '1.0.0');

        $result = new ServerResult('complete', $server);

        self::assertEquals($server->properties(), $result->properties());
    }

    public function testMetaReflectsTheWrappedServerInfo(): void
    {
        $server = new Server('test-server', '2.3.4');

        $result = new ServerResult('complete', $server);

        self::assertSame($server->meta(), $result->meta());
    }
}
