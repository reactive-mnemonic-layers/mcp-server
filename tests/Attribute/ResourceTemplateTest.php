<?php

namespace Alcedo\Rml\McpServer\Tests\Attribute;

use Alcedo\Rml\McpServer\Model\Attribute\ResourceTemplate;
use InvalidArgumentException;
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
        $this->expectException(InvalidArgumentException::class);

        new ResourceTemplate('file:///notes.txt', 'file');
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ResourceTemplate('file:///{path}', ' ');
    }
}
