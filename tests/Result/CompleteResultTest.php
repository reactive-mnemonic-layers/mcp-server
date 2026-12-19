<?php

namespace Alcedo\Rml\McpServer\Tests\Result;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Result\CompleteResult;
use PHPUnit\Framework\TestCase;

class CompleteResultTest extends TestCase
{
    public function testJsonSerializeWithOnlyValues(): void
    {
        $result = new CompleteResult('complete', ['py', 'python']);

        self::assertSame([
            'resultType' => 'complete',
            'completion' => ['values' => ['py', 'python']],
        ], $result->jsonSerialize());
    }

    public function testJsonSerializeIncludesTotalAndHasMoreWhenSet(): void
    {
        $result = new CompleteResult('complete', ['py', 'python'], 10, true);

        self::assertSame([
            'resultType' => 'complete',
            'completion' => ['values' => ['py', 'python'], 'total' => 10, 'hasMore' => true],
        ], $result->jsonSerialize());
    }

    public function testJsonSerializeIncludesMetaWhenNonEmpty(): void
    {
        $result = new CompleteResult('complete', [], meta: ['custom' => 'value']);

        self::assertSame([
            'resultType' => 'complete',
            '_meta' => ['custom' => 'value'],
            'completion' => ['values' => []],
        ], $result->jsonSerialize());
    }

    public function testConstructorRejectsMoreThanOneHundredValues(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('A completion result must not carry more than 100 values');

        new CompleteResult('complete', array_fill(0, 101, 'value'));
    }

    public function testConstructorAcceptsExactlyOneHundredValues(): void
    {
        $result = new CompleteResult('complete', array_fill(0, 100, 'value'));

        self::assertCount(100, $result->jsonSerialize()['completion']['values']);
    }
}
