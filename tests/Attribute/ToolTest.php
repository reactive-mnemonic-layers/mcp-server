<?php

namespace Alcedo\Rml\McpServer\Tests\Attribute;

use Alcedo\Rml\McpServer\Attribute\Tool;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ToolTest extends TestCase
{
    public function testDefaults(): void
    {
        $tool = new Tool('search');

        self::assertSame('search', $tool->name);
        self::assertNull($tool->title);
        self::assertNull($tool->description);
        self::assertSame('__invoke', $tool->method);
    }

    public function testConstructorAssignsAllProperties(): void
    {
        $tool = new Tool('search', 'Search', 'Searches things', 'search');

        self::assertSame('search', $tool->name);
        self::assertSame('Search', $tool->title);
        self::assertSame('Searches things', $tool->description);
        self::assertSame('search', $tool->method);
    }

    public function testRejectsInvalidName(): void
    {
        $this->expectException(ValidationException::class);

        new Tool('has spaces');
    }

    public function testToArray(): void
    {
        $tool = new Tool('search', 'Search', 'Searches things', 'search');

        self::assertSame([
            'name' => 'search',
            'title' => 'Search',
            'description' => 'Searches things',
            'method' => 'search',
        ], $tool->toArray());
    }

    public function testReadableViaReflectionOnDecoratedClass(): void
    {
        $reflection = new ReflectionClass(ToolFixture::class);
        $attribute = $reflection->getAttributes(Tool::class)[0]->newInstance();

        self::assertInstanceOf(Tool::class, $attribute);
        self::assertSame('search', $attribute->name);
        self::assertSame('Search', $attribute->title);
        self::assertSame('search', $attribute->method);
    }

    public function testIsRepeatableOnClass(): void
    {
        $reflection = new ReflectionClass(ToolFixture::class);
        $attributes = $reflection->getAttributes(Tool::class);

        self::assertCount(2, $attributes);
        self::assertSame('search', $attributes[0]->newInstance()->name);
        self::assertSame('search-more', $attributes[1]->newInstance()->name);
    }
}

#[Tool(name: 'search', title: 'Search', method: 'search')]
#[Tool(name: 'search-more', method: 'searchMore')]
class ToolFixture
{
    public function search(): void
    {
    }

    public function searchMore(): void
    {
    }
}
