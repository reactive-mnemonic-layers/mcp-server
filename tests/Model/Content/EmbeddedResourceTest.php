<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Model\Content\EmbeddedResource;
use Alcedo\Rml\McpServer\Model\Resource\TextResourceContents;
use PHPUnit\Framework\TestCase;

class EmbeddedResourceTest extends TestCase
{
    public function testJsonSerialize(): void
    {
        $resource = new EmbeddedResource(new TextResourceContents('file:///notes.txt', 'hello'));

        self::assertSame([
            'type' => 'resource',
            'resource' => ['uri' => 'file:///notes.txt', 'text' => 'hello'],
        ], json_decode(json_encode($resource), true));
    }
}
