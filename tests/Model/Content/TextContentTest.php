<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
use PHPUnit\Framework\TestCase;

class TextContentTest extends TestCase
{
    public function testType(): void
    {
        self::assertSame('text', (new TextContent('hello'))->type());
    }

    public function testJsonSerializeOmitsAnnotationsWhenAbsent(): void
    {
        self::assertSame(['type' => 'text', 'text' => 'hello'], (new TextContent('hello'))->jsonSerialize());
    }

    public function testJsonSerializeIncludesAnnotations(): void
    {
        $content = new TextContent('hello', new Annotations());

        self::assertSame(
            ['type' => 'text', 'text' => 'hello', 'annotations' => []],
            json_decode(json_encode($content), true)
        );
    }
}
