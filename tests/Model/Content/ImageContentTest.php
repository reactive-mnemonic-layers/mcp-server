<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Model\Content\ImageContent;
use InvalidArgumentException;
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

    public function testRejectsNonBase64Data(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ImageContent('not base64!!', 'image/png');
    }

    public function testRejectsNonImageMimeType(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ImageContent(base64_encode('binary'), 'audio/mpeg');
    }
}
