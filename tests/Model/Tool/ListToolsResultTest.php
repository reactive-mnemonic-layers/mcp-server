<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Tool;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Tool\ListToolsResult;
use Alcedo\Rml\McpServer\Model\Tool\Tool;
use PHPUnit\Framework\TestCase;

class ListToolsResultTest extends TestCase
{
    public function testJsonSerializeOmitsUnsetOptionalFields(): void
    {
        $result = new ListToolsResult([]);

        self::assertSame([
            'tools' => [],
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->jsonSerialize());
    }

    public function testToolsAndNextCursorAccessors(): void
    {
        $tool = new Tool('search');

        $result = new ListToolsResult([$tool], 'cursor-1');

        self::assertSame([$tool], $result->tools());
        self::assertSame('cursor-1', $result->nextCursor());
    }

    public function testJsonSerializeIncludesSetFields(): void
    {
        $tool = new Tool('search');

        $result = new ListToolsResult(
            tools: [$tool],
            nextCursor: 'cursor-1',
            ttlMs: 60000,
            cacheScope: 'private',
            meta: ['foo' => 'bar']
        );

        self::assertSame([
            'tools' => [$tool],
            'nextCursor' => 'cursor-1',
            'ttlMs' => 60000,
            'cacheScope' => 'private',
            '_meta' => ['foo' => 'bar'],
        ], $result->jsonSerialize());
    }

    public function testPropertiesAndMeta(): void
    {
        $tool = new Tool('search');

        $result = new ListToolsResult(tools: [$tool], nextCursor: 'cursor-1', meta: ['foo' => 'bar']);

        self::assertSame([
            'tools' => [$tool],
            'ttlMs' => 0,
            'cacheScope' => 'public',
            'nextCursor' => 'cursor-1',
        ], $result->properties());
        self::assertSame(['foo' => 'bar'], $result->meta());
    }

    public function testRejectsNonToolEntries(): void
    {
        $this->expectException(ValidationException::class);

        /** @phpstan-ignore-next-line */
        new ListToolsResult(['not-a-tool']);
    }
}
