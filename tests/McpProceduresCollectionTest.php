<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\McpServer\Contract\NotificationEmitter;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\CompletionProcedure;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\CompletionProvider;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class McpProceduresCollectionTest extends TestCase
{
    private ServerProcedure $serverProcedure;

    private ToolsProcedure $toolsProcedure;

    private PromptsProcedure $promptsProcedure;

    private ResourcesProcedure $resourcesProcedure;

    private McpProtocol $procedures;

    protected function setUp(): void
    {
        $this->serverProcedure = new ServerProcedure();
        $this->toolsProcedure = new ToolsProcedure($this->createMock(ToolsContainer::class));
        $this->promptsProcedure = new PromptsProcedure($this->createMock(PromptsContainer::class));
        $this->resourcesProcedure = new ResourcesProcedure($this->createMock(ResourcesContainer::class));

        $services = [
            ServerProcedure::class => $this->serverProcedure,
            ToolsProcedure::class => $this->toolsProcedure,
            PromptsProcedure::class => $this->promptsProcedure,
            ResourcesProcedure::class => $this->resourcesProcedure,
        ];
        $provider = $this->createMock(ContainerInterface::class);
        $provider->method('has')->willReturnCallback(static fn (string $id): bool => array_key_exists($id, $services));
        $provider->method('get')->willReturnCallback(static fn (string $id) => $services[$id]);

        $this->procedures = new McpProtocol(
            $this->serverProcedure,
            $this->toolsProcedure,
            $this->promptsProcedure,
            $this->resourcesProcedure,
            $provider
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInitRegistersEveryProcedureGroup(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);

        $this->procedures->init($server);

        $this->assertTrue($this->procedures->has('server/discover'));
        $this->assertTrue($this->procedures->has('tools/list'));
        $this->assertSame($server, $this->procedures->getServer());
        $this->assertSame($server, $this->serverProcedure->getServer());
        $this->assertSame($server, $this->toolsProcedure->getServer());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInitIsANoOpWhenCalledAgainForTheSameServer(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);

        $this->procedures->init($server);
        $this->procedures->init($server);

        $this->assertSame($server, $this->procedures->getServer());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInitReloadsProceduresForADifferentServer(): void
    {
        $firstServer = new Server('first-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $secondServer = new Server('second-server', '2.0.0', supportedVersions: ['2026-06-01']);

        $this->procedures->init($firstServer);
        $this->procedures->init($secondServer);

        $this->assertSame($secondServer, $this->procedures->getServer());
        $this->assertSame($secondServer, $this->serverProcedure->getServer());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInitReloadsProceduresWhenOnlyTheVersionChanges(): void
    {
        $firstServer = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $secondServer = new Server('test-server', '2.0.0', supportedVersions: ['2026-06-01']);

        $this->procedures->init($firstServer);
        $this->procedures->init($secondServer);

        $this->assertSame($secondServer, $this->procedures->getServer());
        $this->assertSame($secondServer, $this->serverProcedure->getServer());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInitSucceedsWhenEveryProcedureGroupIsMissing(): void
    {
        $provider = $this->createMock(ContainerInterface::class);
        $provider->method('has')->willReturn(false);
        $procedures = new McpProtocol(null, null, null, null, $provider);
        $server = new Server('test-server', '1.0.0');

        $procedures->init($server);

        $this->assertSame($server, $procedures->getServer());
        $this->assertFalse($procedures->has('tools/list'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInitRegistersOnlyTheConfiguredProcedureGroups(): void
    {
        $services = [ToolsProcedure::class => $this->toolsProcedure];
        $provider = $this->createMock(ContainerInterface::class);
        $provider->method('has')->willReturnCallback(static fn (string $id): bool => array_key_exists($id, $services));
        $provider->method('get')->willReturnCallback(static fn (string $id) => $services[$id]);
        $procedures = new McpProtocol(null, $this->toolsProcedure, null, null, $provider);
        $server = new Server('test-server', '1.0.0');

        $procedures->init($server);

        $this->assertTrue($procedures->has('tools/list'));
        $this->assertTrue($procedures->has('tools/call'));
        $this->assertFalse($procedures->has('server/discover'));
        $this->assertSame($server, $this->toolsProcedure->getServer());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInitRegistersTheSubscriptionsProcedureWhenGiven(): void
    {
        $subscriptionsProcedure = new SubscriptionsProcedure($this->createMock(NotificationEmitter::class));
        $services = [ServerProcedure::class => $this->serverProcedure];
        $provider = $this->createMock(ContainerInterface::class);
        $provider->method('has')->willReturnCallback(static fn (string $id): bool => array_key_exists($id, $services));
        $provider->method('get')->willReturnCallback(static fn (string $id) => $services[$id]);
        $procedures = new McpProtocol($this->serverProcedure, null, null, null, $provider, $subscriptionsProcedure);
        $server = new Server('test-server', '1.0.0');

        $procedures->init($server);

        $this->assertTrue($procedures->has('subscriptions/listen'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInitRegistersTheCompletionProcedureWhenGiven(): void
    {
        $completionProcedure = new CompletionProcedure($this->createMock(CompletionProvider::class));
        $services = [ServerProcedure::class => $this->serverProcedure];
        $provider = $this->createMock(ContainerInterface::class);
        $provider->method('has')->willReturnCallback(static fn (string $id): bool => array_key_exists($id, $services));
        $provider->method('get')->willReturnCallback(static fn (string $id) => $services[$id]);
        $procedures = new McpProtocol(
            $this->serverProcedure,
            null,
            null,
            null,
            $provider,
            completionProcedure: $completionProcedure
        );
        $server = new Server('test-server', '1.0.0');

        $procedures->init($server);

        $this->assertTrue($procedures->has('completion/complete'));
        $this->assertEquals(['completions' => new \stdClass()], $server->capabilities());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testLoadProcedureMapThrowsWhenServerIsNotSetYet(): void
    {
        $method = new \ReflectionMethod(McpProtocol::class, 'loadProcedureMap');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIs('Server not found');

        $method->invoke($this->procedures, $this->serverProcedure);
    }
}
