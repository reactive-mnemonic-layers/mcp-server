<?php

namespace Alcedo\Rml\McpServer\Tests\Result\Tool;

use Alcedo\Rml\McpServer\Model\Content\TextContent;
use Alcedo\Rml\McpServer\Result\Tool\Tool;
use PHPUnit\Framework\TestCase;

class ToolTest extends TestCase
{
    public function testJsonSerializeWithMinimalData(): void
    {
        $content = new TextContent('hello');

        $tool = new Tool('complete', $content);

        self::assertSame([
            'resultType' => 'complete',
            'content' => $content,
            'isError' => false,
        ], $tool->jsonSerialize());
    }

    public function testJsonSerializeIncludesStructuredContentAndMeta(): void
    {
        $content = new TextContent('{"answer":42}');

        $tool = new Tool(
            resultType: 'complete',
            content: $content,
            structuredContent: ['answer' => 42],
            isError: false,
            meta: ['foo' => 'bar']
        );

        self::assertSame([
            'resultType' => 'complete',
            '_meta' => ['foo' => 'bar'],
            'content' => $content,
            'isError' => false,
            'structuredContent' => ['answer' => 42],
        ], $tool->jsonSerialize());
    }

    public function testErrorResultOmitsStructuredContent(): void
    {
        $content = new TextContent('boom');

        $tool = new Tool('complete', $content, isError: true);

        self::assertSame([
            'resultType' => 'complete',
            'content' => $content,
            'isError' => true,
        ], $tool->jsonSerialize());
        self::assertArrayNotHasKey('structuredContent', $tool->properties());
    }
}
