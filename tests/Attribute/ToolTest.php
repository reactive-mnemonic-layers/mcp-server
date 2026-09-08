<?php

namespace Alcedo\Rml\McpServer\Tests\Attribute;

use Alcedo\Rml\McpServer\Attribute\McpTool;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ToolTest extends TestCase
{
    public function testDefaults(): void
    {
        $tool = new McpTool('search');

        self::assertSame('search', $tool->name);
        self::assertNull($tool->title);
        self::assertNull($tool->description);
        self::assertSame('__invoke', $tool->method);
    }

    public function testConstructorAssignsAllProperties(): void
    {
        $tool = new McpTool('search', 'Search', 'Searches things', 'search');

        self::assertSame('search', $tool->name);
        self::assertSame('Search', $tool->title);
        self::assertSame('Searches things', $tool->description);
        self::assertSame('search', $tool->method);
    }

    public function testRejectsInvalidName(): void
    {
        $this->expectException(ValidationException::class);

        new McpTool('has spaces');
    }

    public function testToArray(): void
    {
        $tool = new McpTool('search', 'Search', 'Searches things', 'search');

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
        $attribute = $reflection->getAttributes(McpTool::class)[0]->newInstance();

        self::assertInstanceOf(McpTool::class, $attribute);
        self::assertSame('search', $attribute->name);
        self::assertSame('Search', $attribute->title);
        self::assertSame('search', $attribute->method);
    }

    public function testIsRepeatableOnClass(): void
    {
        $reflection = new ReflectionClass(ToolFixture::class);
        $attributes = $reflection->getAttributes(McpTool::class);

        self::assertCount(2, $attributes);
        self::assertSame('search', $attributes[0]->newInstance()->name);
        self::assertSame('search-more', $attributes[1]->newInstance()->name);
    }
}

#[McpTool(name: 'search', title: 'Search', method: 'search')]
#[McpTool(name: 'search-more', method: 'searchMore')]
class ToolFixture
{
    public function search(): void
    {
    }

    public function searchMore(): void
    {
    }
}
