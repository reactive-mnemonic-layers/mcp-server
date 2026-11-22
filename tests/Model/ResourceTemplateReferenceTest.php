<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\ResourceTemplateReference;
use PHPUnit\Framework\TestCase;

class ResourceTemplateReferenceTest extends TestCase
{
    public function testConstructorRejectsAnEmptyUri(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Resource template reference uri must not be empty');

        new ResourceTemplateReference('   ');
    }

    public function testFromArrayBuildsAReferenceFromTheWireRepresentation(): void
    {
        $reference = ResourceTemplateReference::fromArray(['uri' => 'file:///{path}']);

        self::assertSame('file:///{path}', $reference->uri);
    }

    public function testFromArrayRejectsAMissingUri(): void
    {
        $this->expectException(ValidationException::class);

        ResourceTemplateReference::fromArray([]);
    }

    public function testJsonSerialize(): void
    {
        $reference = new ResourceTemplateReference('file:///{path}');

        self::assertSame(['type' => 'ref/resource', 'uri' => 'file:///{path}'], $reference->jsonSerialize());
    }
}
