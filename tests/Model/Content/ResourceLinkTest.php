<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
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

    public function testJsonSerializeIncludesMetaWhenSet(): void
    {
        $link = new ResourceLink('file:///report.pdf', 'report', meta: ['foo' => 'bar']);

        self::assertSame([
            'type' => 'resource_link',
            'uri' => 'file:///report.pdf',
            'name' => 'report',
            '_meta' => ['foo' => 'bar'],
        ], $link->jsonSerialize());
    }

    public function testOutputParametersOmitsUnsetOptionalFields(): void
    {
        $link = new ResourceLink('file:///report.pdf', 'report');

        self::assertSame([
            'uri' => 'file:///report.pdf',
            'name' => 'report',
        ], $link->outputParameters());
    }

    public function testOutputParametersIncludesMetaWhenSet(): void
    {
        $link = new ResourceLink('file:///report.pdf', 'report', meta: ['foo' => 'bar']);

        self::assertSame([
            'uri' => 'file:///report.pdf',
            'name' => 'report',
            'meta' => ['foo' => 'bar'],
        ], $link->outputParameters());
    }

    public function testOutputParametersIncludesAllSetOptionalFields(): void
    {
        $link = new ResourceLink(
            uri: 'file:///report.pdf',
            name: 'report',
            title: 'Report',
            description: 'Quarterly report',
            mimeType: 'application/pdf',
            size: 1024,
            meta: ['foo' => 'bar']
        );

        self::assertSame([
            'uri' => 'file:///report.pdf',
            'name' => 'report',
            'title' => 'Report',
            'description' => 'Quarterly report',
            'mimeType' => 'application/pdf',
            'size' => 1024,
            'meta' => ['foo' => 'bar'],
        ], $link->outputParameters());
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

    public function testBuildCreatesInstanceFromTemplateOverriddenByArguments(): void
    {
        $template = json_encode(['uri' => 'file:///report.pdf', 'name' => 'report']);
        $annotations = new Annotations(priority: 0.5);

        $link = ResourceLink::build($template, ['title' => 'Report', 'meta' => ['foo' => 'bar']], $annotations);

        self::assertInstanceOf(ResourceLink::class, $link);
        self::assertInstanceOf(ContentBlock::class, $link);
        self::assertSame([
            'type' => 'resource_link',
            'uri' => 'file:///report.pdf',
            'name' => 'report',
            'title' => 'Report',
            'annotations' => $annotations,
            '_meta' => ['foo' => 'bar'],
        ], $link->jsonSerialize());
    }

    public function testBuildArgumentsOverrideTemplateFields(): void
    {
        $template = json_encode(['uri' => 'file:///report.pdf', 'name' => 'report']);

        $link = ResourceLink::build($template, ['name' => 'renamed']);

        self::assertSame('renamed', $link->jsonSerialize()['name']);
    }
}
