<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\McpServer\Exception\ProtocolVersionException;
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
        $server = new Server('test-server', '1.0.0', ['2026-01-01', '2026-06-01']);
        $this->serverRepository->expects(self::once())
            ->method('findByName')
            ->with('test-server')
            ->willReturn($server);

        $discover = new ServerDiscover($this->serverRepository);

        $result = $discover('test-server', '2026-06-01', ['name' => 'test-client', 'version' => '1.0.0']);

        self::assertSame($server, $result);
    }

    public function testInvokeThrowsWhenServerIsNotFound(): void
    {
        $this->serverRepository->expects(self::once())
            ->method('findByName')
            ->with('missing-server')
            ->willReturn(null);

        $discover = new ServerDiscover($this->serverRepository);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Server with name "missing-server" not found');
        $this->expectExceptionCode(404);

        $discover('missing-server', '2026-06-01', ['name' => 'test-client', 'version' => '1.0.0']);
    }

    public function testInvokeThrowsWhenVersionIsNotSupported(): void
    {
        $server = new Server('test-server', '1.0.0', ['2026-01-01', '2026-06-01']);
        $this->serverRepository->expects(self::once())
            ->method('findByName')
            ->with('test-server')
            ->willReturn($server);

        $discover = new ServerDiscover($this->serverRepository);

        try {
            $discover('test-server', '1999-01-01', ['name' => 'test-client', 'version' => '1.0.0']);
            self::fail('Expected ProtocolVersionException was not thrown.');
        } catch (ProtocolVersionException $exception) {
            self::assertSame('Unsupported protocol version', $exception->getMessage());
            self::assertSame(-32022, $exception->getCode());
            self::assertSame([
                'supported' => ['2026-01-01', '2026-06-01'],
                'request' => '1999-01-01',
            ], $exception->getData());
        }
    }

    public function testInvokeThrowsWhenServerSupportsNoVersions(): void
    {
        $server = new Server('test-server', '1.0.0');
        $this->serverRepository->expects(self::once())
            ->method('findByName')
            ->with('test-server')
            ->willReturn($server);

        $discover = new ServerDiscover($this->serverRepository);

        $this->expectException(ProtocolVersionException::class);

        $discover('test-server', '2026-06-01', []);
    }
}
