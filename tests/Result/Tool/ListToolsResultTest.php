<?php

namespace Alcedo\Rml\McpServer\Tests\Result\Tool;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Result\Tool\ListToolsResult;
use PHPUnit\Framework\TestCase;

class ListToolsResultTest extends TestCase
{
    public function testJsonSerializeWithMinimalData(): void
    {
        $result = new ListToolsResult('complete', []);

        self::assertSame([
            'resultType' => 'complete',
            'tools' => [],
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->jsonSerialize());
    }

    public function testJsonSerializeIncludesSetFields(): void
    {
        $tool = ['name' => 'search'];

        $result = new ListToolsResult(
            resultType: 'complete',
            tools: [$tool],
            nextCursor: 'cursor-1',
            ttlMs: 60000,
            cacheScope: 'private',
            meta: ['foo' => 'bar']
        );

        self::assertSame([
            'resultType' => 'complete',
            '_meta' => ['foo' => 'bar'],
            'tools' => [$tool],
            'nextCursor' => 'cursor-1',
            'ttlMs' => 60000,
            'cacheScope' => 'private',
        ], $result->jsonSerialize());
    }

    public function testPropertiesIncludeCachingHintsWhenTtlIsZeroAndMetaIsExposed(): void
    {
        $tool = ['name' => 'search'];

        $result = new ListToolsResult('complete', [$tool], 'cursor-1', meta: ['foo' => 'bar']);

        self::assertSame([
            'tools' => [$tool],
            'nextCursor' => 'cursor-1',
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->properties());
        self::assertSame(['foo' => 'bar'], $result->meta());
    }

    public function testNextCursorIsOmittedWhenNull(): void
    {
        $result = new ListToolsResult('complete', []);

        self::assertArrayNotHasKey('nextCursor', $result->properties());
    }

    public function testRejectsAnInvalidCacheScope(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache scope: must be "public" or "private"');

        new ListToolsResult('complete', [], cacheScope: 'shared');
    }

    public function testRejectsANegativeTtl(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache ttlMs: must be zero or positive');

        new ListToolsResult('complete', [], ttlMs: -1);
    }
}
