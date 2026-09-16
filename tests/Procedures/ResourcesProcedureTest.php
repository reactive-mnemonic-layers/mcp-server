<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Result\Resource\ListResourceResult;
use Alcedo\Rml\McpServer\Result\Resource\Resource;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ResourcesProcedureTest extends TestCase
{
    private ResourcesContainer&MockObject $resourcesContainer;

    protected function setUp(): void
    {
        $this->resourcesContainer = $this->createMock(ResourcesContainer::class);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetProceduresMapExposesList(): void
    {
        $server = new Server('test-server', '1.0.0');
        $procedure = new ResourcesProcedure($this->resourcesContainer);

        self::assertSame([
            'resources/list' => [ResourcesProcedure::class, 'list'],
        ], $procedure->getProceduresMap($server));
    }

    public function testListWrapsTheContainerResourcesInAResult(): void
    {
        $resources = [new Resource('file:///notes.txt', 'notes')];
        $this->resourcesContainer->expects(self::once())
            ->method('list')
            ->with('cursor-1')
            ->willReturn($resources);

        $procedure = new ResourcesProcedure($this->resourcesContainer);

        $result = $procedure->list([], 'cursor-1');

        self::assertInstanceOf(ListResourceResult::class, $result);
        self::assertSame([
            'resultType' => 'complete',
            'resources' => $resources,
        ], $result->jsonSerialize());
    }

    public function testListDefaultsToAnEmptyCursor(): void
    {
        $this->resourcesContainer->expects(self::once())
            ->method('list')
            ->with('')
            ->willReturn([]);

        $procedure = new ResourcesProcedure($this->resourcesContainer);

        $procedure->list([]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNameAndCapabilities(): void
    {
        $procedure = new ResourcesProcedure($this->resourcesContainer);

        self::assertSame('resources', $procedure->name());
        self::assertSame(['listChanged' => true, 'subscribe' => true], $procedure->capabilities());
    }
}
