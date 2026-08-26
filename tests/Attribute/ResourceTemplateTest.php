<?php

namespace Alcedo\Rml\McpServer\Tests\Attribute;

use Alcedo\Rml\McpServer\Attribute\ResourceTemplate;
use Alcedo\Rml\McpServer\Exception\ValidationException;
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
}
