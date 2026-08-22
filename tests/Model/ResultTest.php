<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Contract\Model;
use Alcedo\Rml\McpServer\Model\Result;
use PHPUnit\Framework\TestCase;

class ResultTest extends TestCase
{
    public function testJsonSerializeWithoutMeta(): void
    {
        $result = new Result('complete', ['name' => 'default']);

        self::assertSame([
            'resultType' => 'complete',
            'name' => 'default',
        ], $result->jsonSerialize());
    }

    public function testJsonSerializeWithMeta(): void
    {
        $result = new Result('complete', ['name' => 'default'], ['key' => 'value']);

        self::assertSame([
            'resultType' => 'complete',
            '_meta' => ['key' => 'value'],
            'name' => 'default',
        ], $result->jsonSerialize());
    }

    public function testFromModel(): void
    {
        $model = $this->createMock(Model::class);
        $model->expects(self::once())->method('properties')->willReturn(['name' => 'default']);
        $model->expects(self::once())->method('meta')->willReturn(['key' => 'value']);

        $result = Result::fromModel('complete', $model);

        self::assertSame([
            'resultType' => 'complete',
            '_meta' => ['key' => 'value'],
            'name' => 'default',
        ], $result->jsonSerialize());
    }

    public function testWithMetaSetsAndOverridesEntry(): void
    {
        $result = new Result('complete', []);

        $result->withMeta('key', 'value');
        self::assertTrue($result->hasMeta('key'));
        self::assertSame(['resultType' => 'complete', '_meta' => ['key' => 'value']], $result->jsonSerialize());

        $result->withMeta('key', 'other');
        self::assertSame(['resultType' => 'complete', '_meta' => ['key' => 'other']], $result->jsonSerialize());
    }

    public function testHasMetaReturnsFalseWhenUnset(): void
    {
        $result = new Result('complete', []);

        self::assertFalse($result->hasMeta('key'));
    }

    public function testWithoutMetaRemovesEntry(): void
    {
        $result = new Result('complete', [], ['key' => 'value']);

        $result->withoutMeta('key');

        self::assertFalse($result->hasMeta('key'));
        self::assertSame(['resultType' => 'complete'], $result->jsonSerialize());
    }

    public function testWithoutMetaIsNoopWhenUnset(): void
    {
        $result = new Result('complete', []);

        $result->withoutMeta('key');

        self::assertFalse($result->hasMeta('key'));
    }

    public function testWithPropertySetsAndOverridesEntry(): void
    {
        $result = new Result('complete', []);

        $result->withProperty('name', 'default');
        self::assertTrue($result->hasProperty('name'));
        self::assertSame(['resultType' => 'complete', 'name' => 'default'], $result->jsonSerialize());

        $result->withProperty('name', 'other');
        self::assertSame(['resultType' => 'complete', 'name' => 'other'], $result->jsonSerialize());
    }

    public function testHasPropertyReturnsFalseWhenUnset(): void
    {
        $result = new Result('complete', []);

        self::assertFalse($result->hasProperty('name'));
    }

    public function testWithoutPropertyRemovesEntry(): void
    {
        $result = new Result('complete', ['name' => 'default']);

        $result->withoutProperty('name');

        self::assertFalse($result->hasProperty('name'));
        self::assertSame(['resultType' => 'complete'], $result->jsonSerialize());
    }

    public function testWithoutPropertyIsNoopWhenUnset(): void
    {
        $result = new Result('complete', []);

        $result->withoutProperty('name');

        self::assertFalse($result->hasProperty('name'));
    }
}
