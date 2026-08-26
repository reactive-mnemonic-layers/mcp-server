<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Icon;
use PHPUnit\Framework\TestCase;

class IconTest extends TestCase
{
    public function testJsonSerializeOmitsOptionalFields(): void
    {
        $icon = new Icon('https://example.com/icon.png');

        self::assertSame(['src' => 'https://example.com/icon.png'], $icon->jsonSerialize());
    }

    public function testJsonSerializeIncludesOptionalFields(): void
    {
        $icon = new Icon('data:image/png;base64,abc', 'image/png', ['48x48'], 'dark');

        self::assertSame([
            'src' => 'data:image/png;base64,abc',
            'mimeType' => 'image/png',
            'sizes' => ['48x48'],
            'theme' => 'dark',
        ], $icon->jsonSerialize());
    }

    public function testRejectsInvalidSrc(): void
    {
        $this->expectException(ValidationException::class);

        new Icon('ftp://example.com/icon.png');
    }
}
