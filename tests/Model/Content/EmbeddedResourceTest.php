<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Content;

use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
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

    public function testJsonSerializeIncludesAnnotationsWhenSet(): void
    {
        $annotations = new Annotations(priority: 0.5);
        $resource = new EmbeddedResource(new TextResourceContents('file:///notes.txt', 'hello'), $annotations);

        self::assertSame([
            'type' => 'resource',
            'resource' => ['uri' => 'file:///notes.txt', 'text' => 'hello'],
            'annotations' => ['priority' => 0.5],
        ], json_decode(json_encode($resource), true));
    }

    public function testJsonSerializeIncludesMetaWhenSet(): void
    {
        $resource = new EmbeddedResource(
            new TextResourceContents('file:///notes.txt', 'hello'),
            meta: ['foo' => 'bar']
        );

        self::assertSame([
            'type' => 'resource',
            'resource' => ['uri' => 'file:///notes.txt', 'text' => 'hello'],
            '_meta' => ['foo' => 'bar'],
        ], json_decode(json_encode($resource), true));
    }

    public function testOutputParametersReturnsTheResourceContentsJsonSerialize(): void
    {
        $resource = new EmbeddedResource(new TextResourceContents('file:///notes.txt', 'hello'));

        self::assertSame(['uri' => 'file:///notes.txt', 'text' => 'hello'], $resource->outputParameters());
    }

    public function testBuildCreatesInstanceFromTextResourceTemplate(): void
    {
        $template = json_encode(['uri' => 'file:///notes.txt', 'mimeType' => 'text/plain']);
        $annotations = new Annotations(priority: 0.5);

        $resource = EmbeddedResource::build($template, ['text' => 'hello', 'meta' => ['foo' => 'bar']], $annotations);

        self::assertInstanceOf(EmbeddedResource::class, $resource);
        self::assertInstanceOf(ContentBlock::class, $resource);
        self::assertSame([
            'type' => 'resource',
            'resource' => ['uri' => 'file:///notes.txt', 'mimeType' => 'text/plain', 'text' => 'hello'],
            'annotations' => ['priority' => 0.5],
            '_meta' => ['foo' => 'bar'],
        ], json_decode(json_encode($resource), true));
    }

    public function testBuildCreatesInstanceFromBlobResourceTemplate(): void
    {
        $blob = base64_encode('binary');
        $template = json_encode(['uri' => 'file:///notes.bin', 'mimeType' => 'application/octet-stream']);

        $resource = EmbeddedResource::build($template, ['blob' => $blob]);

        self::assertSame([
            'type' => 'resource',
            'resource' => ['uri' => 'file:///notes.bin', 'mimeType' => 'application/octet-stream', 'blob' => $blob],
        ], json_decode(json_encode($resource), true));
    }

    public function testBuildThrowsWhenUriIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        EmbeddedResource::build('{}', ['mimeType' => 'text/plain', 'text' => 'hello']);
    }
}
