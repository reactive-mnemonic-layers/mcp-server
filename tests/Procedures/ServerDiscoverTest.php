<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Exception\UnsupportedProtocolVersionError;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Result\ServerResult;
use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ServerDiscoverTest extends TestCase
{

    public function testInvokeReturnsServerWhenVersionIsSupported(): void
    {
        $server = new Server('default', '1.0.0', supportedVersions: ['2026-01-01', '2026-06-01']);
        $discover = new ServerProcedure();
        $discover->setServer($server);

        $result = $discover->discover([
            'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
        ]);

        self::assertEquals(new ServerResult('complete', $server), $result);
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
        $server = new Server('default', '1.0.0', supportedVersions: ['2026-01-01', '2026-06-28']);
        $discover = new ServerProcedure();
        $discover->setServer($server);

        try {
            $discover->discover([
                'io.modelcontextprotocol/protocolVersion' => '2025-11-01',
                'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
            ]);
            self::fail('Expected an UNSUPPORTED_PROTOCOL error was not thrown.');
        } catch (ErrorException $exception) {
            // A JSON-RPC ErrorException, so the JSON-RPC server reports its code, message
            // and data as they are, rather than a generic INTERNAL_ERROR.
            self::assertSame('Unsupported protocol version', $exception->getMessage());
            self::assertSame(-32022, $exception->getCode());
            self::assertSame([
                'supported' => ['2026-01-01', '2026-06-28'],
                'requested' => '2025-11-01',
            ], $exception->toError()->data());
            self::assertInstanceOf(UnsupportedProtocolVersionError::class, $exception->getPrevious());
        }
    }

    public function testInvokeThrowsWhenServerSupportsNoVersions(): void
    {
        $server = new Server('default', '1.0.0');
        $discover = new ServerProcedure();
        $discover->setServer($server);

        $this->expectException(ErrorException::class);
        $this->expectExceptionCode(-32022);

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
