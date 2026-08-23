<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Content\AudioContent;
use InvalidArgumentException;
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

    public function testRejectsNonBase64Data(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AudioContent('not base64!!', 'audio/mpeg');
    }

    public function testRejectsNonAudioMimeType(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AudioContent(base64_encode('binary'), 'image/png');
    }
}
