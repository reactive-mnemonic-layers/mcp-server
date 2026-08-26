<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Resource;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Resource\BlobResourceContents;
use PHPUnit\Framework\TestCase;

class BlobResourceContentsTest extends TestCase
{
    public function testJsonSerialize(): void
    {
        $blob = base64_encode('binary');
        $contents = new BlobResourceContents('file:///image.png', $blob, 'image/png');

        self::assertSame([
            'uri' => 'file:///image.png',
            'mimeType' => 'image/png',
            'blob' => $blob,
        ], $contents->jsonSerialize());
    }

    public function testRejectsNonBase64Blob(): void
    {
        $this->expectException(ValidationException::class);

        new BlobResourceContents('file:///image.png', 'not base64!!');
    }

    public function testRejectsUriWithoutScheme(): void
    {
        $this->expectException(ValidationException::class);

        new BlobResourceContents('image.png', base64_encode('binary'));
    }
}
