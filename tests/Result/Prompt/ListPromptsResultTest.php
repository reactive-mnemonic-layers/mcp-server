<?php

namespace Alcedo\Rml\McpServer\Tests\Result\Prompt;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Result\Prompt\ListPromptsResult;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use PHPUnit\Framework\TestCase;

class ListPromptsResultTest extends TestCase
{
    public function testJsonSerializeWithMinimalData(): void
    {
        $result = new ListPromptsResult('completed', []);

        self::assertSame([
            'resultType' => 'completed',
            'prompts' => [],
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->jsonSerialize());
    }

    public function testJsonSerializeIncludesSetFields(): void
    {
        $prompt = new Prompt('summarize');

        $result = new ListPromptsResult(
            resultType: 'completed',
            prompts: [$prompt],
            nextCursor: 'cursor-1',
            ttlMs: 60000,
            cacheScope: 'private',
            meta: ['foo' => 'bar']
        );

        self::assertSame([
            'resultType' => 'completed',
            '_meta' => ['foo' => 'bar'],
            'prompts' => [$prompt],
            'nextCursor' => 'cursor-1',
            'ttlMs' => 60000,
            'cacheScope' => 'private',
        ], $result->jsonSerialize());
    }

    public function testPropertiesIncludeCachingHintsWhenTtlIsZeroAndMetaIsExposedSeparately(): void
    {
        $prompt = new Prompt('summarize');

        $result = new ListPromptsResult('completed', [$prompt], 'cursor-1', meta: ['foo' => 'bar']);

        self::assertSame([
            'prompts' => [$prompt],
            'nextCursor' => 'cursor-1',
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->properties());
        self::assertSame(['foo' => 'bar'], $result->meta());
    }

    public function testNextCursorIsOmittedWhenNull(): void
    {
        $result = new ListPromptsResult('completed', []);

        self::assertArrayNotHasKey('nextCursor', $result->properties());
    }

    public function testAdditionalPropertiesAreMergedIntoTheOutput(): void
    {
        $result = new ListPromptsResult(
            'completed',
            [],
            additionalProperties: ['total' => 3]
        );

        self::assertSame([
            'resultType' => 'completed',
            'prompts' => [],
            'ttlMs' => 0,
            'cacheScope' => 'public',
            'total' => 3,
        ], $result->jsonSerialize());
    }

    public function testRejectsAnInvalidCacheScope(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache scope: must be "public" or "private"');

        new ListPromptsResult('complete', [], cacheScope: 'shared');
    }

    public function testRejectsANegativeTtl(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache ttlMs: must be zero or positive');

        new ListPromptsResult('complete', [], ttlMs: -1);
    }
}
