<?php

namespace Alcedo\Rml\McpServer\Tests\Attribute;

use Alcedo\Rml\McpServer\Attribute\Prompt;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Prompt\PromptArgument;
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
}
