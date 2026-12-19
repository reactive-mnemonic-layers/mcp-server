<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Content\AudioContent;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use PHPUnit\Framework\TestCase;

class AudioContentTest extends TestCase
{
    public function testJsonSerialize(): void
    {
        $content = new AudioContent(base64_encode('binary'), 'audio/mpeg');

        self::assertSame([
            'type' => 'audio',
            'data' => base64_encode('binary'),
            'mimeType' => 'audio/mpeg',
        ], $content->jsonSerialize());
    }

    public function testJsonSerializeIncludesAnnotationsWhenSet(): void
    {
        $annotations = new Annotations(priority: 0.5);
        $content = new AudioContent(base64_encode('binary'), 'audio/mpeg', $annotations);

        self::assertSame([
            'type' => 'audio',
            'data' => base64_encode('binary'),
            'mimeType' => 'audio/mpeg',
            'annotations' => $annotations,
        ], $content->jsonSerialize());
    }

    public function testJsonSerializeIncludesMetaWhenSet(): void
    {
        $content = new AudioContent(base64_encode('binary'), 'audio/mpeg', meta: ['foo' => 'bar']);

        self::assertSame([
            'type' => 'audio',
            'data' => base64_encode('binary'),
            'mimeType' => 'audio/mpeg',
            '_meta' => ['foo' => 'bar'],
        ], $content->jsonSerialize());
    }

    public function testOutputParametersOmitsMetaWhenAbsent(): void
    {
        $content = new AudioContent(base64_encode('binary'), 'audio/mpeg');

        self::assertSame([
            'data' => base64_encode('binary'),
            'mimeType' => 'audio/mpeg',
        ], $content->outputParameters());
    }

    public function testOutputParametersIncludesMetaWhenSet(): void
    {
        $content = new AudioContent(base64_encode('binary'), 'audio/mpeg', meta: ['foo' => 'bar']);

        self::assertSame([
            'data' => base64_encode('binary'),
            'mimeType' => 'audio/mpeg',
            'meta' => ['foo' => 'bar'],
        ], $content->outputParameters());
    }

    public function testRejectsNonBase64Data(): void
    {
        $this->expectException(ValidationException::class);

        new AudioContent('not base64!!', 'audio/mpeg');
    }

    public function testRejectsNonAudioMimeType(): void
    {
        $this->expectException(ValidationException::class);

        new AudioContent(base64_encode('binary'), 'image/png');
    }

    public function testBuildCreatesInstanceFromTemplateOverriddenByArguments(): void
    {
        $data = base64_encode('binary');
        $template = json_encode(['data' => $data, 'mimeType' => 'audio/wav']);
        $annotations = new Annotations(priority: 0.5);

        $content = AudioContent::build($template, ['mimeType' => 'audio/mpeg', 'meta' => ['foo' => 'bar']], $annotations);

        self::assertInstanceOf(AudioContent::class, $content);
        self::assertInstanceOf(ContentBlock::class, $content);
        self::assertSame([
            'type' => 'audio',
            'data' => $data,
            'mimeType' => 'audio/mpeg',
            'annotations' => $annotations,
            '_meta' => ['foo' => 'bar'],
        ], $content->jsonSerialize());
    }

    public function testBuildUsesArgumentsWhenTemplateHasNoData(): void
    {
        $data = base64_encode('binary');

        $content = AudioContent::build('{}', ['data' => $data, 'mimeType' => 'audio/mpeg']);

        self::assertSame([
            'type' => 'audio',
            'data' => $data,
            'mimeType' => 'audio/mpeg',
        ], $content->jsonSerialize());
    }

    public function testBuildThrowsWhenDataIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        AudioContent::build('{}', ['mimeType' => 'audio/mpeg']);
    }

    public function testBuildThrowsWhenMimeTypeIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        AudioContent::build('{}', ['data' => base64_encode('binary')]);
    }
}
