<?php

namespace Alcedo\Rml\McpServer\Tests\Attribute;

use Alcedo\Rml\McpServer\Model\Attribute\Tool;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Model\Tool\ToolAnnotations;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class ToolTest extends TestCase
{
    public function testDefaults(): void
    {
        $tool = new Tool('search');

        self::assertSame('search', $tool->name);
        self::assertSame(['type' => 'object'], $tool->inputSchema);
        self::assertNull($tool->outputSchema);
    }

    public function testRejectsInvalidName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Tool('has spaces');
    }

    public function testRejectsNonObjectInputSchema(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Tool('search', inputSchema: ['type' => 'array']);
    }

    public function testRejectsNonIconEntries(): void
    {
        $this->expectException(InvalidArgumentException::class);

        /** @phpstan-ignore-next-line */
        new Tool('search', icons: ['not-an-icon']);
    }

    public function testReadableViaReflectionOnDecoratedMethod(): void
    {
        $reflection = new ReflectionMethod(ToolFixture::class, 'search');
        $attribute = $reflection->getAttributes(Tool::class)[0]->newInstance();

        self::assertInstanceOf(Tool::class, $attribute);
        self::assertSame('search', $attribute->name);
        self::assertInstanceOf(ToolAnnotations::class, $attribute->annotations);
        self::assertCount(1, $attribute->icons);
        self::assertInstanceOf(Icon::class, $attribute->icons[0]);
        self::assertSame(
            ['title' => 'Search', 'readOnlyHint' => true],
            $attribute->annotations->jsonSerialize()
        );
    }
}

class ToolFixture
{
    #[Tool(
        name: 'search',
        annotations: new ToolAnnotations(title: 'Search', readOnlyHint: true),
        icons: [new Icon('https://example.com/icon.png')]
    )]
    public function search(): void
    {
    }
}
