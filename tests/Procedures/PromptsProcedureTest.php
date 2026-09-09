<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Result\Prompt\ListPromptsResult;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PromptsProcedureTest extends TestCase
{
    private PromptsContainer&MockObject $promptsContainer;

    protected function setUp(): void
    {
        $this->promptsContainer = $this->createMock(PromptsContainer::class);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetProceduresMapExposesList(): void
    {
        $server = new Server('test-server', '1.0.0');
        $procedure = new PromptsProcedure($this->promptsContainer);

        self::assertSame([
            'prompts/list' => [PromptsProcedure::class, 'list'],
        ], $procedure->getProceduresMap($server));
    }

    public function testListWrapsTheContainerPromptsInAResult(): void
    {
        $prompts = [new Prompt('summarize')];
        $this->promptsContainer->expects(self::once())
            ->method('list')
            ->with('cursor-1')
            ->willReturn($prompts);

        $procedure = new PromptsProcedure($this->promptsContainer);

        $result = $procedure->list([], 'cursor-1');

        self::assertInstanceOf(ListPromptsResult::class, $result);
        self::assertSame([
            'resultType' => 'completed',
            'prompts' => $prompts,
        ], $result->jsonSerialize());
    }

    public function testListDefaultsToAnEmptyCursor(): void
    {
        $this->promptsContainer->expects(self::once())
            ->method('list')
            ->with('')
            ->willReturn([]);

        $procedure = new PromptsProcedure($this->promptsContainer);

        $procedure->list([]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNameAndCapabilities(): void
    {
        $procedure = new PromptsProcedure($this->promptsContainer);

        self::assertSame('prompts', $procedure->name());
        self::assertSame(['listChanged' => true], $procedure->capabilities());
    }
}
