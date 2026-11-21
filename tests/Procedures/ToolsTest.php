<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\McpServer\Attribute\McpTool;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Result\Tool\ListToolsResult;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ToolsTest extends TestCase
{
    private ToolsContainer&MockObject $repository;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(ToolsContainer::class);
    }

    public function testListWrapsTheRepositoryToolsInAResult(): void
    {
        $tools = [new McpTool('search')];
        $this->repository->expects(self::once())
            ->method('list')
            ->with(base64_encode('10|1'))
            ->willReturn($tools);

        $procedure = new ToolsProcedure($this->repository);

        $result = $procedure->list([
            'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
        ]);

        self::assertInstanceOf(ListToolsResult::class, $result);
        self::assertSame([
            'resultType' => 'complete',
            'tools' => $tools,
            'nextCursor' => base64_encode('10|2'),
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->jsonSerialize());
    }

    public function testListForwardsAGivenCursorToTheRepository(): void
    {
        $cursor = base64_encode('10|3');
        $this->repository->expects(self::once())
            ->method('list')
            ->with($cursor)
            ->willReturn([]);

        $procedure = new ToolsProcedure($this->repository);

        $result = $procedure->list([], $cursor);

        self::assertSame(base64_encode('10|4'), $result->jsonSerialize()['nextCursor']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetProceduresMapExposesListAndCall(): void
    {
        $server = new Server('default', '1.0.0');
        $procedure = new ToolsProcedure($this->repository);

        self::assertSame([
            'tools/list' => [ToolsProcedure::class, 'list'],
            'tools/call' => [ToolsProcedure::class, 'call'],
        ], $procedure->getProceduresMap($server));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNameAndCapabilities(): void
    {
        $procedure = new ToolsProcedure($this->repository);

        self::assertSame('tools', $procedure->name());
        self::assertSame(['listChanged' => true], $procedure->capabilities());
    }
}
