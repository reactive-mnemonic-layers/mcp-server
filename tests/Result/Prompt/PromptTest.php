<?php

namespace Alcedo\Rml\McpServer\Tests\Result\Prompt;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use Alcedo\Rml\McpServer\Result\Prompt\PromptArgument;
use Alcedo\Rml\McpServer\Result\Prompt\PromptMessage;
use Alcedo\Rml\McpServer\Role;
use PHPUnit\Framework\TestCase;

class PromptTest extends TestCase
{
    public function testConstructsWithArguments(): void
    {
        $prompt = new Prompt('summarize', arguments: [new PromptArgument('topic', required: true)]);

        self::assertSame('summarize', $prompt->name);
        self::assertCount(1, $prompt->arguments);
    }

    public function testRejectsInvalidName(): void
    {
        $this->expectException(ValidationException::class);

        new Prompt('has spaces');
    }

    public function testRejectsNonPromptArgumentEntries(): void
    {
        $this->expectException(ValidationException::class);

        /** @phpstan-ignore-next-line */
        new Prompt('summarize', arguments: ['topic']);
    }

    public function testRejectsNonIconEntries(): void
    {
        $this->expectException(ValidationException::class);

        /** @phpstan-ignore-next-line */
        new Prompt('summarize', icons: ['not-an-icon']);
    }

    public function testJsonSerializeReturnsOnlyTheNameWhenNothingElseIsSet(): void
    {
        $prompt = new Prompt('summarize');

        self::assertSame(['name' => 'summarize'], $prompt->jsonSerialize());
    }

    public function testJsonSerializeIncludesSetOptionalFields(): void
    {
        $argument = new PromptArgument('topic', required: true);
        $icon = new Icon('https://example.com/icon.png');

        $prompt = new Prompt(
            'summarize',
            title: 'Summarize',
            description: 'Summarize a topic',
            arguments: [$argument],
            icons: [$icon],
            meta: ['foo' => 'bar']
        );

        self::assertSame([
            'name' => 'summarize',
            'title' => 'Summarize',
            'description' => 'Summarize a topic',
            'arguments' => [$argument],
            'icons' => [$icon],
            'meta' => ['foo' => 'bar'],
        ], $prompt->jsonSerialize());
    }

    public function testBuildPromptMessagesDoesNothingWhenThereAreNoMessages(): void
    {
        $prompt = new Prompt('summarize', arguments: [new PromptArgument('topic', required: true)]);

        $prompt->buildPromptMessages([]);

        self::assertSame([], $prompt->messages);
    }

    public function testBuildPromptMessagesThrowsWhenARequiredArgumentIsMissing(): void
    {
        $prompt = new Prompt(
            'summarize',
            arguments: [new PromptArgument('topic', required: true)],
            messages: [new PromptMessage(Role::User, 'Summarize {topic}')]
        );

        $this->expectException(ValidationException::class);

        $prompt->buildPromptMessages([]);
    }

    public function testBuildPromptMessagesBuildsEachMessage(): void
    {
        $message = new PromptMessage(Role::User, 'Summarize {topic}');
        $prompt = new Prompt(
            'summarize',
            arguments: [new PromptArgument('topic', required: true)],
            messages: [$message]
        );

        $prompt->buildPromptMessages(['topic' => 'cats']);

        self::assertSame([
            'role' => 'user',
            'content' => ['type' => 'text', 'text' => 'Summarize cats'],
        ], json_decode(json_encode($message), true));
    }
}
