<?php

namespace Alcedo\Rml\McpServer\Tests\Attribute;

use Alcedo\Rml\McpServer\Model\Attribute\Resource;
use InvalidArgumentException;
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
        $this->expectException(InvalidArgumentException::class);

        new Resource('notes.txt', 'notes');
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Resource('file:///notes.txt', ' ');
    }

    public function testRejectsNegativeSize(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Resource('file:///notes.txt', 'notes', size: -1);
    }
}
