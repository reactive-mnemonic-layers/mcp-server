<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Resource;

use Alcedo\Rml\McpServer\Model\Resource\BlobResourceContents;
use Alcedo\Rml\McpServer\Model\Resource\ResourceContents;
use Alcedo\Rml\McpServer\Model\Resource\TextResourceContents;
use PHPUnit\Framework\TestCase;

class ResourceContentsTest extends TestCase
{
    public function testCreateReturnsTextResourceContentsWhenTextIsGiven(): void
    {
        $contents = ResourceContents::create([
            'uri' => 'file:///notes.txt',
            'mimeType' => 'text/plain',
            'text' => 'hello',
        ]);

        self::assertInstanceOf(TextResourceContents::class, $contents);
        self::assertSame([
            'uri' => 'file:///notes.txt',
            'mimeType' => 'text/plain',
            'text' => 'hello',
        ], $contents->jsonSerialize());
    }

    public function testCreateReturnsBlobResourceContentsWhenBlobIsGiven(): void
    {
        $blob = base64_encode('binary');

        $contents = ResourceContents::create([
            'uri' => 'file:///notes.bin',
            'mimeType' => 'application/octet-stream',
            'blob' => $blob,
        ]);

        self::assertInstanceOf(BlobResourceContents::class, $contents);
        self::assertSame([
            'uri' => 'file:///notes.bin',
            'mimeType' => 'application/octet-stream',
            'blob' => $blob,
        ], $contents->jsonSerialize());
    }

    public function testCreatePrefersBlobOverTextWhenBothAreGiven(): void
    {
        $blob = base64_encode('binary');

        $contents = ResourceContents::create([
            'uri' => 'file:///notes.bin',
            'mimeType' => 'application/octet-stream',
            'blob' => $blob,
            'text' => 'hello',
        ]);

        self::assertInstanceOf(BlobResourceContents::class, $contents);
    }

    public function testCreateThrowsWhenUriIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ResourceContents::create(['mimeType' => 'text/plain', 'text' => 'hello']);
    }

    public function testCreateThrowsWhenMimeTypeIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ResourceContents::create(['uri' => 'file:///notes.txt', 'text' => 'hello']);
    }

    public function testCreateThrowsWhenNeitherBlobNorTextIsGiven(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ResourceContents::create(['uri' => 'file:///notes.txt', 'mimeType' => 'text/plain']);
    }

    public function testGetUrlPartReturnsTheParsedUriComponent(): void
    {
        $contents = ResourceContents::create([
            'uri' => 'file:///path/to/notes.txt',
            'mimeType' => 'text/plain',
            'text' => 'hello',
        ]);

        self::assertSame('file', $contents->getUrlPart('scheme'));
        self::assertSame('/path/to/notes.txt', $contents->getUrlPart('path'));
    }

    public function testGetUrlPartReturnsNullForAnUnsetComponent(): void
    {
        $contents = ResourceContents::create([
            'uri' => 'file:///notes.txt',
            'mimeType' => 'text/plain',
            'text' => 'hello',
        ]);

        self::assertNull($contents->getUrlPart('host'));
    }
}
