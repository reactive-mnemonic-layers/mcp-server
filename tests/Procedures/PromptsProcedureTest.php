<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Result\Prompt\GetPromptResult;
use Alcedo\Rml\McpServer\Result\Prompt\ListPromptsResult;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use Alcedo\Rml\McpServer\Result\Prompt\PromptMessage;
use Alcedo\Rml\McpServer\Role;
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
            'prompts/get' => [PromptsProcedure::class, 'get'],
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

    public function testGetBuildsThePromptMessagesAndReturnsAGetPromptResult(): void
    {
        $message = new PromptMessage(Role::User, 'Summarize {topic}');
        $prompt = new Prompt('summarize', description: 'A summary prompt', messages: [$message]);
        $this->promptsContainer->expects(self::once())
            ->method('get')
            ->with('summarize')
            ->willReturn($prompt);

        $procedure = new PromptsProcedure($this->promptsContainer);

        $result = $procedure->get([], 'summarize', ['topic' => 'cats']);

        self::assertInstanceOf(GetPromptResult::class, $result);
        self::assertSame([
            'resultType' => 'complete',
            'messages' => [$message],
            'description' => 'A summary prompt',
        ], $result->jsonSerialize());
        self::assertSame([
            'role' => 'user',
            'content' => ['type' => 'text', 'text' => 'Summarize cats'],
        ], json_decode(json_encode($message), true));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNameAndCapabilities(): void
    {
        $procedure = new PromptsProcedure($this->promptsContainer);

        self::assertSame('prompts', $procedure->name());
        self::assertSame(['listChanged' => true], $procedure->capabilities());
    }
}
