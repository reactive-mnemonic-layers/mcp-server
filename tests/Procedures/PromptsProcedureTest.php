<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Repository\PromptContainer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PromptsProcedureTest extends TestCase
{
    private PromptContainer&MockObject $repository;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(PromptContainer::class);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetProceduresMapExposesList(): void
    {
        $server = new Server('test-server', '1.0.0');
        $procedure = new PromptsProcedure($this->repository);

        self::assertSame([
            'prompts/list' => [PromptsProcedure::class, 'list'],
        ], $procedure->getProceduresMap($server));
    }

    public function testListDelegatesToTheRepository(): void
    {
        $this->repository->expects(self::once())
            ->method('list')
            ->with('cursor-1')
            ->willReturn(['prompt']);

        $procedure = new PromptsProcedure($this->repository);

        self::assertSame(['prompt'], $procedure->list('cursor-1'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNameAndCapabilities(): void
    {
        $procedure = new PromptsProcedure($this->repository);

        self::assertSame('prompts', $procedure->name());
        self::assertSame(['listChanged' => true], $procedure->capabilities());
    }
}
