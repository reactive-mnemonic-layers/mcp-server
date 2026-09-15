<?php

namespace Alcedo\Rml\McpServer\Tests\Result\Prompt;

use Alcedo\Rml\McpServer\Result\Prompt\GetPromptResult;
use Alcedo\Rml\McpServer\Result\Prompt\PromptMessage;
use Alcedo\Rml\McpServer\Role;
use PHPUnit\Framework\TestCase;

class GetPromptResultTest extends TestCase
{
    public function testJsonSerializeWithMinimalData(): void
    {
        $message = new PromptMessage(Role::User, 'hello');
        $message->buildPromptMessage([]);

        $result = new GetPromptResult('complete', [$message]);

        self::assertSame([
            'resultType' => 'complete',
            'messages' => [$message],
        ], $result->jsonSerialize());
    }

    public function testJsonSerializeIncludesDescriptionAndAdditionalProperties(): void
    {
        $message = new PromptMessage(Role::User, 'hello');
        $message->buildPromptMessage([]);

        $result = new GetPromptResult(
            'complete',
            [$message],
            description: 'A summary prompt',
            additionalProperties: ['foo' => 'bar']
        );

        self::assertSame([
            'resultType' => 'complete',
            'messages' => [$message],
            'description' => 'A summary prompt',
            'foo' => 'bar',
        ], $result->jsonSerialize());
    }

    public function testRejectsNonPromptMessageEntries(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        /** @phpstan-ignore-next-line */
        new GetPromptResult('complete', ['not-a-prompt-message']);
    }
}
