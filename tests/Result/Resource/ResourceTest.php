<?php

namespace Alcedo\Rml\McpServer\Tests\Result\Resource;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Result\Resource\Resource;
use PHPUnit\Framework\TestCase;

class ResourceTest extends TestCase
{
    public function testConstructsWithValidUri(): void
    {
        $resource = new Resource('file:///notes.txt', 'notes');

        self::assertSame('file:///notes.txt', $resource->uri);
        self::assertSame('notes', $resource->name);
    }

    public function testRejectsUriWithoutScheme(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid resource uri');

        new Resource('notes.txt', 'notes');
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Resource name must not be empty');

        new Resource('file:///notes.txt', ' ');
    }

    public function testRejectsNegativeSize(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Resource size must not be negative');

        new Resource('file:///notes.txt', 'notes', size: -1);
    }

    public function testRejectsNonIconEntries(): void
    {
        $this->expectException(ValidationException::class);

        /** @phpstan-ignore-next-line */
        new Resource('file:///notes.txt', 'notes', icons: ['not-an-icon']);
    }

    public function testJsonSerializeWithMinimalData(): void
    {
        $resource = new Resource('file:///notes.txt', 'notes');

        self::assertSame([
            'uri' => 'file:///notes.txt',
            'name' => 'notes',
        ], $resource->jsonSerialize());
    }

    public function testJsonSerializeKeepsAZeroSize(): void
    {
        $resource = new Resource('file:///notes.txt', 'notes', size: 0);

        self::assertSame([
            'uri' => 'file:///notes.txt',
            'name' => 'notes',
            'size' => 0,
        ], $resource->jsonSerialize());
    }

    public function testJsonSerializeIncludesSetOptionalFields(): void
    {
        $annotations = new Annotations();
        $icon = new Icon('https://example.com/icon.png');

        $resource = new Resource(
            uri: 'file:///notes.txt',
            name: 'notes',
            title: 'Notes',
            description: 'A text file',
            mimeType: 'text/plain',
            size: 1024,
            annotations: $annotations,
            icons: [$icon]
        );

        self::assertSame([
            'uri' => 'file:///notes.txt',
            'name' => 'notes',
            'title' => 'Notes',
            'description' => 'A text file',
            'mimeType' => 'text/plain',
            'size' => 1024,
            'annotations' => $annotations,
            'icons' => [$icon],
        ], $resource->jsonSerialize());
    }
}
