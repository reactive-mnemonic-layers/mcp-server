<?php

namespace Alcedo\Rml\McpServer\Tests\Attribute;

use Alcedo\Rml\McpServer\Attribute\Resource;
use Alcedo\Rml\McpServer\Exception\ValidationException;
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

        new Resource('notes.txt', 'notes');
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(ValidationException::class);

        new Resource('file:///notes.txt', ' ');
    }

    public function testRejectsNegativeSize(): void
    {
        $this->expectException(ValidationException::class);

        new Resource('file:///notes.txt', 'notes', size: -1);
    }

    public function testRejectsNonIconEntries(): void
    {
        $this->expectException(ValidationException::class);

        /** @phpstan-ignore-next-line */
        new Resource('file:///notes.txt', 'notes', icons: ['not-an-icon']);
    }
}
