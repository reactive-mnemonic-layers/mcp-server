<?php

namespace Alcedo\Rml\McpServer\Tests\Result\Resource;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Result\Resource\ListResourceTemplatesResult;
use Alcedo\Rml\McpServer\Result\Resource\ResourceTemplate;
use PHPUnit\Framework\TestCase;

class ListResourceTemplatesResultTest extends TestCase
{
    public function testJsonSerializeWithMinimalData(): void
    {
        $result = new ListResourceTemplatesResult('completed', []);

        self::assertSame([
            'resultType' => 'completed',
            'resourceTemplates' => [],
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->jsonSerialize());
    }

    public function testJsonSerializeIncludesSetFields(): void
    {
        $template = new ResourceTemplate('file:///{path}', 'file');

        $result = new ListResourceTemplatesResult(
            resultType: 'completed',
            resourceTemplates: [$template],
            nextCursor: 'cursor-1',
            ttlMs: 60000,
            cacheScope: 'private',
            meta: ['foo' => 'bar']
        );

        self::assertSame([
            'resultType' => 'completed',
            '_meta' => ['foo' => 'bar'],
            'resourceTemplates' => [$template],
            'nextCursor' => 'cursor-1',
            'ttlMs' => 60000,
            'cacheScope' => 'private',
        ], $result->jsonSerialize());
    }

    public function testPropertiesIncludeCachingHintsWhenTtlIsZeroAndMetaIsExposedSeparately(): void
    {
        $template = new ResourceTemplate('file:///{path}', 'file');

        $result = new ListResourceTemplatesResult('completed', [$template], 'cursor-1', meta: ['foo' => 'bar']);

        self::assertSame([
            'resourceTemplates' => [$template],
            'nextCursor' => 'cursor-1',
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->properties());
        self::assertSame(['foo' => 'bar'], $result->meta());
    }

    public function testNextCursorIsOmittedWhenNull(): void
    {
        $result = new ListResourceTemplatesResult('completed', []);

        self::assertArrayNotHasKey('nextCursor', $result->properties());
    }

    public function testAdditionalPropertiesAreMergedIntoTheOutput(): void
    {
        $result = new ListResourceTemplatesResult(
            'completed',
            [],
            additionalProperties: ['total' => 3]
        );

        self::assertSame([
            'resultType' => 'completed',
            'resourceTemplates' => [],
            'ttlMs' => 0,
            'cacheScope' => 'public',
            'total' => 3,
        ], $result->jsonSerialize());
    }

    public function testRejectsAnInvalidCacheScope(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache scope: must be "public" or "private"');

        new ListResourceTemplatesResult('complete', [], cacheScope: 'shared');
    }

    public function testRejectsANegativeTtl(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache ttlMs: must be zero or positive');

        new ListResourceTemplatesResult('complete', [], ttlMs: -1);
    }
}
