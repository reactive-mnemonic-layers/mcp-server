<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;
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
}
