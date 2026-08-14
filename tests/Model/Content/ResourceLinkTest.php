<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Model\Content\ResourceLink;
use InvalidArgumentException;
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

    public function testRejectsUriWithoutScheme(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ResourceLink('report.pdf', 'report');
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ResourceLink('file:///report.pdf', ' ');
    }

    public function testRejectsNegativeSize(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ResourceLink('file:///report.pdf', 'report', size: -1);
    }
}
