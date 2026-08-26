<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Content\ResourceLink;
use PHPUnit\Framework\TestCase;

class ResourceLinkTest extends TestCase
{
    public function testJsonSerialize(): void
    {
        $link = new ResourceLink('file:///report.pdf', 'report');

        self::assertSame([
            'type' => 'resource_link',
            'uri' => 'file:///report.pdf',
            'name' => 'report',
        ], $link->jsonSerialize());
    }

    public function testJsonSerializeIncludesSetFields(): void
    {
        $annotations = new Annotations(priority: 0.5);
        $link = new ResourceLink(
            uri: 'file:///report.pdf',
            name: 'report',
            title: 'Report',
            description: 'Quarterly report',
            mimeType: 'application/pdf',
            size: 1024,
            annotations: $annotations
        );

        self::assertSame([
            'type' => 'resource_link',
            'uri' => 'file:///report.pdf',
            'name' => 'report',
            'title' => 'Report',
            'description' => 'Quarterly report',
            'mimeType' => 'application/pdf',
            'size' => 1024,
            'annotations' => $annotations,
        ], $link->jsonSerialize());
    }

    public function testRejectsUriWithoutScheme(): void
    {
        $this->expectException(ValidationException::class);

        new ResourceLink('report.pdf', 'report');
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(ValidationException::class);

        new ResourceLink('file:///report.pdf', ' ');
    }

    public function testRejectsNegativeSize(): void
    {
        $this->expectException(ValidationException::class);

        new ResourceLink('file:///report.pdf', 'report', size: -1);
    }
}
