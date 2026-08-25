<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Contract\Transport;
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

    public function testServe(): void
    {
        $rpcRequest = new Request('test.method', [], 'test-id');
        $rpcResponse = new Response('success', null, 'test-id');
        $rpcServer = $this->createMock(\Alcedo\Rml\JsonRpc\Server::class);
        $rpcServer->expects($this->once())
            ->method('execute')
            ->with($rpcRequest)
            ->willReturn($rpcResponse);
        $transport = $this->createMock(Transport::class);
        $transport->expects($this->once())
            ->method('read')
            ->willReturn($rpcRequest);
        $transport->expects($this->once())
            ->method('validatePreExecution')
            ->with($rpcRequest);
        $transport->expects($this->once())
            ->method('validatePostExecution')
            ->with($rpcResponse);
        $transport->expects($this->once())
            ->method('write')
            ->with($rpcResponse);

        $result = new Server('test-server', '1.0.0')->serve($rpcServer, $transport);
        $this->assertSame($rpcResponse, $result);
    }
}
