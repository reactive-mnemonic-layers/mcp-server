<?php

namespace Alcedo\Rml\McpServer\Tests\Result\Resource;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Result\Resource\ResourceTemplate;
use PHPUnit\Framework\TestCase;

class ResourceTemplateTest extends TestCase
{
    public function testConstructsWithValidTemplate(): void
    {
        $template = new ResourceTemplate('file:///{path}', 'file');

        self::assertSame('file:///{path}', $template->uriTemplate);
    }

    public function testRejectsTemplateWithoutExpression(): void
    {
        $this->expectException(ValidationException::class);

        new ResourceTemplate('file:///notes.txt', 'file');
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(ValidationException::class);

        new ResourceTemplate('file:///{path}', ' ');
    }

    public function testRejectsNonIconEntries(): void
    {
        $this->expectException(ValidationException::class);

        /** @phpstan-ignore-next-line */
        new ResourceTemplate('file:///{path}', 'file', icons: ['not-an-icon']);
    }

    public function testJsonSerializeWithMinimalData(): void
    {
        $template = new ResourceTemplate('file:///{path}', 'file');

        self::assertSame([
            'uriTemplate' => 'file:///{path}',
            'name' => 'file',
        ], $template->jsonSerialize());
    }

    public function testJsonSerializeIncludesSetOptionalFields(): void
    {
        $annotations = new Annotations();
        $icon = new Icon('https://example.com/icon.png');

        $template = new ResourceTemplate(
            'file:///{path}',
            'file',
            title: 'File',
            description: 'A file on disk',
            mimeType: 'text/plain',
            annotations: $annotations,
            icons: [$icon]
        );

        self::assertSame([
            'uriTemplate' => 'file:///{path}',
            'name' => 'file',
            'title' => 'File',
            'description' => 'A file on disk',
            'mimeType' => 'text/plain',
            'annotations' => $annotations,
            'icons' => [$icon],
        ], $template->jsonSerialize());
    }
}
