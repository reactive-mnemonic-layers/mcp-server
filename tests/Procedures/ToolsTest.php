<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\McpServer\Model\Result;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\Tool\ListToolsResult;
use Alcedo\Rml\McpServer\Model\Tool\Tool;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\ToolRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ToolsTest extends TestCase
{
    private ToolRepository&MockObject $repository;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(ToolRepository::class);
    }

    public function testListReturnsResultFromRepository(): void
    {
        $listToolsResult = new ListToolsResult([new Tool('search')], 'cursor-1');
        $this->repository->expects(self::once())
            ->method('findList')
            ->with('cursor-0')
            ->willReturn($listToolsResult);

        $tools = new ToolsProcedure($this->repository);

        $result = $tools->list('cursor-0', [
            'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
        ]);

        self::assertEquals(Result::fromModel('complete', $listToolsResult), $result);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetProceduresMapExposesList(): void
    {
        $server = new Server('default', '1.0.0');
        $tools = new ToolsProcedure($this->repository);

        self::assertSame([
            'tools/list' => [ToolsProcedure::class, 'list'],
        ], $tools->getProceduresMap($server));
    }
}
