<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Model\Content\AudioContent;
use Alcedo\Rml\McpServer\Model\Content\ContentTypes;
use Alcedo\Rml\McpServer\Model\Content\EmbeddedResource;
use Alcedo\Rml\McpServer\Model\Content\ImageContent;
use Alcedo\Rml\McpServer\Model\Content\ResourceLink;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ContentTypesTest extends TestCase
{
    /**
     * @return array<string, array{ContentTypes, class-string}>
     */
    public static function classMapProvider(): array
    {
        return [
            'text' => [ContentTypes::TEXT, TextContent::class],
            'audio' => [ContentTypes::AUDIO, AudioContent::class],
            'image' => [ContentTypes::IMAGE, ImageContent::class],
            'embedded_resource' => [ContentTypes::EMBEDDED_RESOURCE, EmbeddedResource::class],
            'resource_link' => [ContentTypes::RESOURCE_LINK, ResourceLink::class],
        ];
    }

    #[DataProvider('classMapProvider')]
    public function testGetClassMapsEachCaseToItsContentBlockClass(ContentTypes $type, string $expectedClass): void
    {
        self::assertSame($expectedClass, $type->getClass());
    }
}
