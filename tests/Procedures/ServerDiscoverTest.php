<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\McpServer\Exception\UnsupportedProtocolVersionError;
use Alcedo\Rml\McpServer\Model\Result;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Repository\ServerRepository;
use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ServerDiscoverTest extends TestCase
{

    public function testInvokeReturnsServerWhenVersionIsSupported(): void
    {
        $server = new Server('default', '1.0.0', ['2026-01-01', '2026-06-01']);
        $discover = new ServerProcedure();
        $discover->setServer($server);

        $result = $discover->discover([
            'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
        ]);

        self::assertEquals(Result::fromModel('complete', $server), $result);
    }

    public function testInvokeThrowsWhenServerIsNotFound(): void
    {
        $discover = new ServerProcedure();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('No MCP server found');
        $this->expectExceptionCode(404);

        $discover->discover([
            'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0']
        ]);
    }

    public function testInvokeThrowsWhenVersionIsNotSupported(): void
    {
        $server = new Server('default', '1.0.0', ['2026-01-01', '2026-06-28']);
        $discover = new ServerProcedure();
        $discover->setServer($server);

        try {
            $discover->discover([
                'io.modelcontextprotocol/protocolVersion' => '2025-11-01',
                'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
            ]);
            self::fail('Expected UnsupportedProtocolVersionError was not thrown.');
        } catch (UnsupportedProtocolVersionError $exception) {
            self::assertSame('Unsupported protocol version', $exception->getMessage());
            self::assertSame(-32022, $exception->getCode());
            self::assertSame([
                'supported' => ['2026-01-01', '2026-06-28'],
                'requested' => '2025-11-01',
            ], $exception->getData());
        }
    }

    public function testInvokeThrowsWhenServerSupportsNoVersions(): void
    {
        $server = new Server('default', '1.0.0');
        $discover = new ServerProcedure();
        $discover->setServer($server);

        $this->expectException(UnsupportedProtocolVersionError::class);

        $discover->discover([
            'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
        ]);
    }

    public function testGetProceduresMapExposesDiscover(): void
    {
        $server = new Server('default', '1.0.0');
        $discover = new ServerProcedure();

        $this->assertSame([
            'server/discover' => [ServerProcedure::class, 'discover'],
        ], $discover->getProceduresMap($server));
    }
}
