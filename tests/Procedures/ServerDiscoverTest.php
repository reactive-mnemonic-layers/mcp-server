<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\McpServer\Exception\UnsupportedProtocolVersionError;
use Alcedo\Rml\McpServer\Model\Result;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ServerDiscover;
use Alcedo\Rml\McpServer\Repository\ServerRepository;
use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ServerDiscoverTest extends TestCase
{
    private ServerRepository&MockObject $serverRepository;

    protected function setUp(): void
    {
        $this->serverRepository = $this->createMock(ServerRepository::class);
    }

    public function testInvokeReturnsServerWhenVersionIsSupported(): void
    {
        $server = new Server('default', '1.0.0', ['2026-01-01', '2026-06-01']);
        $this->serverRepository->expects(self::once())
            ->method('findByName')
            ->with('default')
            ->willReturn($server);

        $discover = new ServerDiscover($this->serverRepository);

        $result = $discover([
            'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
        ]);

        self::assertEquals(Result::fromModel('complete', $server), $result);
    }

    public function testInvokeThrowsWhenServerIsNotFound(): void
    {
        $this->serverRepository->expects(self::once())
            ->method('findByName')
            ->with('default')
            ->willReturn(null);

        $discover = new ServerDiscover($this->serverRepository);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Server with name "default" not found');
        $this->expectExceptionCode(404);

        $discover([
            'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0']
        ]);
    }

    public function testInvokeThrowsWhenVersionIsNotSupported(): void
    {
        $server = new Server('default', '1.0.0', ['2026-01-01', '2026-06-28']);
        $this->serverRepository->expects(self::once())
            ->method('findByName')
            ->with('default')
            ->willReturn($server);

        $discover = new ServerDiscover($this->serverRepository);

        try {
            $discover([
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
        $this->serverRepository->expects(self::once())
            ->method('findByName')
            ->with('default')
            ->willReturn($server);

        $discover = new ServerDiscover($this->serverRepository);

        $this->expectException(UnsupportedProtocolVersionError::class);

        $discover([
            'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
        ]);
    }
}
