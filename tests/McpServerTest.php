<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Contract\Transport;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class McpServerTest extends TestCase
{
    private ServerProcedure $serverProcedure;

    private ToolsProcedure $toolsProcedure;

    private McpProtocol $procedures;

    private Transport|MockObject $transport;

    private McpServer $mcpServer;

    protected function setUp(): void
    {
        $this->serverProcedure = new ServerProcedure();
        $this->toolsProcedure = new ToolsProcedure($this->createMock(ToolsContainer::class));
        $promptsProcedure = new PromptsProcedure($this->createMock(PromptsContainer::class));
        $resourcesProcedure = new ResourcesProcedure($this->createMock(ResourcesContainer::class));

        $services = [
            ServerProcedure::class => $this->serverProcedure,
            ToolsProcedure::class => $this->toolsProcedure,
            PromptsProcedure::class => $promptsProcedure,
            ResourcesProcedure::class => $resourcesProcedure,
        ];
        $provider = $this->createMock(ContainerInterface::class);
        $provider->method('has')->willReturnCallback(static fn (string $id): bool => array_key_exists($id, $services));
        $provider->method('get')->willReturnCallback(static fn (string $id) => $services[$id]);

        $this->procedures = new McpProtocol(
            $this->serverProcedure,
            $this->toolsProcedure,
            $promptsProcedure,
            $resourcesProcedure,
            $provider
        );

        $this->transport = $this->createMock(Transport::class);
        $this->mcpServer = new McpServer($this->procedures, new RequestFactory());
        $this->mcpServer->withTransport($this->transport);
    }

    private function discoverRequest(): Request
    {
        return new Request('server/discover', [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
                'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
            ],
        ], 'request-1');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleThrowsWhenNoTransportIsSet(): void
    {
        $mcpServer = new McpServer($this->procedures, new RequestFactory());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIs('No server transport set');

        $mcpServer->handle(new Server('test-server', '1.0.0'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleExecutesTheRequestAgainstTheGivenServer(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $request = $this->discoverRequest();

        $this->transport->expects($this->once())->method('validateInput');
        $this->transport->expects($this->once())->method('read')->willReturn($request);
        $this->transport->expects($this->once())->method('validatePreExecution')->with($request);
        $this->transport->expects($this->once())->method('validatePostExecution');
        $this->transport->expects($this->once())->method('write');

        $response = $this->mcpServer->handle($server);

        $this->assertFalse($response->isError());
        $this->assertSame('request-1', $response->id());
        $this->assertSame($server, $this->serverProcedure->getServer());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleDoesNotWriteForANotification(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $request = new Request('server/discover', [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
                'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
            ],
        ]);

        $this->transport->method('read')->willReturn($request);
        $this->transport->expects($this->never())->method('write');

        $this->mcpServer->handle($server);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleInitializesTheProceduresOnlyOncePerServer(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $this->transport->method('read')->willReturn($this->discoverRequest());

        $this->mcpServer->handle($server);
        $this->mcpServer->handle($server);

        $this->assertSame($server, $this->serverProcedure->getServer());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInDevModeExposesTheOriginalExceptionAsErrorData(): void
    {
        $promptsContainer = $this->createMock(PromptsContainer::class);
        $promptsContainer->method('get')->willThrowException(new \RuntimeException('boom'));
        $promptsProcedure = new PromptsProcedure($promptsContainer);
        $serverProcedure = new ServerProcedure();
        $toolsProcedure = new ToolsProcedure($this->createMock(ToolsContainer::class));
        $resourcesProcedure = new ResourcesProcedure($this->createMock(ResourcesContainer::class));

        $services = [
            ServerProcedure::class => $serverProcedure,
            ToolsProcedure::class => $toolsProcedure,
            PromptsProcedure::class => $promptsProcedure,
            ResourcesProcedure::class => $resourcesProcedure,
        ];
        $provider = $this->createMock(ContainerInterface::class);
        $provider->method('has')->willReturnCallback(static fn (string $id): bool => array_key_exists($id, $services));
        $provider->method('get')->willReturnCallback(static fn (string $id) => $services[$id]);

        $procedures = new McpProtocol($serverProcedure, $toolsProcedure, $promptsProcedure, $resourcesProcedure, $provider);
        $mcpServer = (new McpServer($procedures, new RequestFactory()))
            ->withTransport($this->transport)
            ->inDevMode();

        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $request = new Request('prompts/get', [
            'name' => 'summarize',
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
                'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
            ],
        ], 'request-1');
        $this->transport->method('read')->willReturn($request);

        $response = $mcpServer->handle($server);

        $this->assertTrue($response->isError());
        $this->assertSame('boom', $response->error()->data()['message']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInDevModeReturnsSelfForFluentChaining(): void
    {
        $this->assertSame($this->mcpServer, $this->mcpServer->inDevMode());
    }
}
