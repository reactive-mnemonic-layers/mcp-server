<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Tool;

use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Model\Tool\Tool;
use Alcedo\Rml\McpServer\Model\Tool\ToolAnnotations;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ToolTest extends TestCase
{
    public function testJsonSerializeOmitsUnsetFields(): void
    {
        $tool = new Tool('search');

        self::assertSame([
            'name' => 'search',
            'inputSchema' => ['type' => 'object'],
        ], $tool->jsonSerialize());
    }

    public function testJsonSerializeIncludesSetFields(): void
    {
        $annotations = new ToolAnnotations(readOnlyHint: true);
        $icon = new Icon('https://example.com/icon.png');

        $tool = new Tool(
            name: 'search',
            title: 'Search',
            description: 'Searches the web',
            inputSchema: ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]],
            outputSchema: ['type' => 'object', 'properties' => ['results' => ['type' => 'array']]],
            annotations: $annotations,
            icons: [$icon],
            meta: ['foo' => 'bar']
        );

        self::assertSame([
            '_meta' => ['foo' => 'bar'],
            'name' => 'search',
            'title' => 'Search',
            'description' => 'Searches the web',
            'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]],
            'outputSchema' => ['type' => 'object', 'properties' => ['results' => ['type' => 'array']]],
            'annotations' => $annotations,
            'icons' => [$icon],
        ], $tool->jsonSerialize());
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

    public function testRejectsNonObjectOutputSchema(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Tool('search', outputSchema: ['type' => 'array']);
    }

    public function testRejectsNonIconEntries(): void
    {
        $this->expectException(InvalidArgumentException::class);

        /** @phpstan-ignore-next-line */
        new Tool('search', icons: ['not-an-icon']);
    }

    public function testFromArrayWithMinimalData(): void
    {
        $tool = Tool::fromArray([
            'name' => 'search',
            'inputSchema' => ['type' => 'object'],
            'annotations' => null,
        ]);

        self::assertSame([
            'name' => 'search',
            'inputSchema' => ['type' => 'object'],
        ], $tool->jsonSerialize());
    }

    public function testFromArrayWithFullData(): void
    {
        $tool = Tool::fromArray([
            'name' => 'search',
            'title' => 'Search',
            'description' => 'Searches the web',
            'inputSchema' => ['type' => 'object'],
            'outputSchema' => ['type' => 'object'],
            'annotations' => ['readOnlyHint' => true],
            'icons' => [['src' => 'https://example.com/icon.png']],
            'meta' => ['foo' => 'bar'],
        ]);

        self::assertEquals([
            '_meta' => ['foo' => 'bar'],
            'name' => 'search',
            'title' => 'Search',
            'description' => 'Searches the web',
            'inputSchema' => ['type' => 'object'],
            'outputSchema' => ['type' => 'object'],
            'annotations' => new ToolAnnotations(readOnlyHint: true),
            'icons' => [new Icon('https://example.com/icon.png')],
        ], $tool->jsonSerialize());
    }
}
