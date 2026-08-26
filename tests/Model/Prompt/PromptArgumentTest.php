<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Prompt;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Prompt\PromptArgument;
use PHPUnit\Framework\TestCase;

class PromptArgumentTest extends TestCase
{
    public function testJsonSerialize(): void
    {
        $argument = new PromptArgument('topic', description: 'Topic to summarize', required: true);

        self::assertSame([
            'name' => 'topic',
            'description' => 'Topic to summarize',
            'required' => true,
        ], $argument->jsonSerialize());
    }

    public function testJsonSerializeIncludesTitleWhenSet(): void
    {
        $argument = new PromptArgument('topic', title: 'Topic');

        self::assertSame([
            'name' => 'topic',
            'title' => 'Topic',
        ], $argument->jsonSerialize());
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(ValidationException::class);

        new PromptArgument(' ');
    }
}
