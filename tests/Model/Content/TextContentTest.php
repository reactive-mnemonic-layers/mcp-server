<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
use PHPUnit\Framework\TestCase;

class TextContentTest extends TestCase
{
    public function testType(): void
    {
        self::assertSame('text', (new TextContent('hello'))->type());
    }

    public function testJsonSerializeOmitsAnnotationsAndMetaWhenAbsent(): void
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

    public function testJsonSerializeIncludesMetaWhenSet(): void
    {
        $content = new TextContent('hello', meta: ['foo' => 'bar']);

        self::assertSame(
            ['type' => 'text', 'text' => 'hello', '_meta' => ['foo' => 'bar']],
            $content->jsonSerialize()
        );
    }

    public function testOutputParametersReturnsTextWhenNotJson(): void
    {
        self::assertSame(['text' => 'hello'], (new TextContent('hello'))->outputParameters());
    }

    public function testOutputParametersIncludesMetaWhenNotJson(): void
    {
        $content = new TextContent('hello', meta: ['foo' => 'bar']);

        self::assertSame(['text' => 'hello', 'meta' => ['foo' => 'bar']], $content->outputParameters());
    }

    public function testOutputParametersReturnsDecodedJsonWhenTextIsAJsonObject(): void
    {
        $content = new TextContent('{"foo":"bar"}');

        self::assertSame(['foo' => 'bar'], $content->outputParameters());
    }

    public function testOutputParametersFiltersNullAndEmptyArrayValuesFromDecodedJson(): void
    {
        $content = new TextContent('{"foo":"bar","baz":null,"qux":[]}');

        self::assertSame(['foo' => 'bar'], $content->outputParameters());
    }

    public function testBuildReplacesPlaceholdersWithArguments(): void
    {
        $content = TextContent::build('Hello {name}!', ['name' => 'World']);

        self::assertInstanceOf(TextContent::class, $content);
        self::assertInstanceOf(ContentBlock::class, $content);
        self::assertSame(['type' => 'text', 'text' => 'Hello World!'], $content->jsonSerialize());
    }

    public function testBuildKeepsAnnotationsAndExtractsMetaWithoutTreatingItAsAPlaceholder(): void
    {
        $annotations = new Annotations(priority: 0.5);

        $content = TextContent::build(
            'Hello {name}!',
            ['name' => 'World', 'meta' => ['foo' => 'bar']],
            $annotations
        );

        self::assertSame([
            'type' => 'text',
            'text' => 'Hello World!',
            'annotations' => $annotations,
            '_meta' => ['foo' => 'bar'],
        ], $content->jsonSerialize());
    }

    public function testBuildDefaultsMetaToEmptyArrayWhenAbsent(): void
    {
        $content = TextContent::build('Hello {name}!', ['name' => 'World']);

        self::assertSame(['text' => 'Hello World!'], $content->outputParameters());
    }
}
