<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Model\Content\ImageContent;
use PHPUnit\Framework\TestCase;

class ImageContentTest extends TestCase
{
    public function testJsonSerialize(): void
    {
        $content = new ImageContent(base64_encode('binary'), 'image/png');

        self::assertSame([
            'type' => 'image',
            'data' => base64_encode('binary'),
            'mimeType' => 'image/png',
        ], $content->jsonSerialize());
    }

    public function testJsonSerializeIncludesAnnotationsWhenSet(): void
    {
        $annotations = new Annotations(priority: 0.5);
        $content = new ImageContent(base64_encode('binary'), 'image/png', $annotations);

        self::assertSame([
            'type' => 'image',
            'data' => base64_encode('binary'),
            'mimeType' => 'image/png',
            'annotations' => $annotations,
        ], $content->jsonSerialize());
    }

    public function testJsonSerializeIncludesMetaWhenSet(): void
    {
        $content = new ImageContent(base64_encode('binary'), 'image/png', meta: ['foo' => 'bar']);

        self::assertSame([
            'type' => 'image',
            'data' => base64_encode('binary'),
            'mimeType' => 'image/png',
            '_meta' => ['foo' => 'bar'],
        ], $content->jsonSerialize());
    }

    public function testOutputParametersOmitsMetaWhenAbsent(): void
    {
        $content = new ImageContent(base64_encode('binary'), 'image/png');

        self::assertSame([
            'data' => base64_encode('binary'),
            'mimeType' => 'image/png',
        ], $content->outputParameters());
    }

    public function testOutputParametersIncludesMetaWhenSet(): void
    {
        $content = new ImageContent(base64_encode('binary'), 'image/png', meta: ['foo' => 'bar']);

        self::assertSame([
            'data' => base64_encode('binary'),
            'mimeType' => 'image/png',
            'meta' => ['foo' => 'bar'],
        ], $content->outputParameters());
    }

    public function testRejectsNonBase64Data(): void
    {
        $this->expectException(ValidationException::class);

        new ImageContent('not base64!!', 'image/png');
    }

    public function testRejectsNonImageMimeType(): void
    {
        $this->expectException(ValidationException::class);

        new ImageContent(base64_encode('binary'), 'audio/mpeg');
    }

    public function testBuildCreatesInstanceFromTemplateOverriddenByArguments(): void
    {
        $data = base64_encode('binary');
        $template = json_encode(['data' => $data, 'mimeType' => 'image/jpeg']);
        $annotations = new Annotations(priority: 0.5);

        $content = ImageContent::build($template, ['mimeType' => 'image/png', 'meta' => ['foo' => 'bar']], $annotations);

        self::assertInstanceOf(ImageContent::class, $content);
        self::assertInstanceOf(ContentBlock::class, $content);
        self::assertSame([
            'type' => 'image',
            'data' => $data,
            'mimeType' => 'image/png',
            'annotations' => $annotations,
            '_meta' => ['foo' => 'bar'],
        ], $content->jsonSerialize());
    }

    public function testBuildThrowsWhenDataIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ImageContent::build('{}', ['mimeType' => 'image/png']);
    }

    public function testBuildThrowsWhenMimeTypeIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ImageContent::build('{}', ['data' => base64_encode('binary')]);
    }
}
