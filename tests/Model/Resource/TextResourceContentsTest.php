<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Resource;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Resource\TextResourceContents;
use PHPUnit\Framework\TestCase;

class TextResourceContentsTest extends TestCase
{
    public function testJsonSerialize(): void
    {
        $contents = new TextResourceContents('file:///notes.txt', 'hello', 'text/plain');

        self::assertSame([
            'uri' => 'file:///notes.txt',
            'mimeType' => 'text/plain',
            'text' => 'hello',
        ], $contents->jsonSerialize());
    }

    public function testRejectsUriWithoutScheme(): void
    {
        $this->expectException(ValidationException::class);

        new TextResourceContents('notes.txt', 'hello');
    }
}
