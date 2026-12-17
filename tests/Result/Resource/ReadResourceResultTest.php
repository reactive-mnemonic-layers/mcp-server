<?php

namespace Alcedo\Rml\McpServer\Tests\Result\Resource;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Resource\TextResourceContents;
use Alcedo\Rml\McpServer\Result\Resource\ReadResourceResult;
use PHPUnit\Framework\TestCase;

class ReadResourceResultTest extends TestCase
{
    public function testJsonSerializeWithMinimalData(): void
    {
        $content = new TextResourceContents('file:///notes.txt', 'hello world', 'text/plain');

        $result = new ReadResourceResult('complete', [$content]);

        self::assertSame([
            'resultType' => 'complete',
            'contents' => [$content],
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->jsonSerialize());
    }

    public function testJsonSerializeIncludesCustomCachingHints(): void
    {
        $content = new TextResourceContents('file:///notes.txt', 'hello world', 'text/plain');

        $result = new ReadResourceResult('complete', [$content], ttlMs: 60000, cacheScope: 'private');

        self::assertSame(60000, $result->ttlMs());
        self::assertSame('private', $result->cacheScope());
        self::assertSame([
            'resultType' => 'complete',
            'contents' => [$content],
            'ttlMs' => 60000,
            'cacheScope' => 'private',
        ], $result->jsonSerialize());
    }

    public function testJsonSerializeIncludesMetaAndAdditionalProperties(): void
    {
        $content = new TextResourceContents('file:///notes.txt', 'hello world', 'text/plain');

        $result = new ReadResourceResult(
            'complete',
            [$content],
            meta: ['io.modelcontextprotocol/serverInfo' => ['name' => 'test-server', 'version' => '1.0.0']],
            additionalProperties: ['foo' => 'bar']
        );

        self::assertSame([
            'resultType' => 'complete',
            '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'test-server', 'version' => '1.0.0']],
            'contents' => [$content],
            'ttlMs' => 0,
            'cacheScope' => 'public',
            'foo' => 'bar',
        ], $result->jsonSerialize());
    }

    public function testRejectsNonResourceContentsEntries(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid resource contents');

        /** @phpstan-ignore-next-line */
        new ReadResourceResult('complete', ['not-resource-contents']);
    }

    public function testRejectsAnInvalidCacheScope(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache scope: must be "public" or "private"');

        new ReadResourceResult('complete', [], cacheScope: 'shared');
    }

    public function testRejectsANegativeTtl(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache ttlMs: must be zero or positive');

        new ReadResourceResult('complete', [], ttlMs: -1);
    }
}
