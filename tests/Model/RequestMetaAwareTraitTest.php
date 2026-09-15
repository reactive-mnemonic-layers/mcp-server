<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Model\RequestMetaAwareTrait;
use PHPUnit\Framework\TestCase;

class RequestMetaAwareTraitTest extends TestCase
{
    private function subject(): object
    {
        return new class {
            use RequestMetaAwareTrait;
        };
    }

    public function testGetRequestMetaDefaultsToAnEmptyArray(): void
    {
        self::assertSame([], $this->subject()->getRequestMeta());
    }

    public function testSetMetaIsReturnedByGetRequestMeta(): void
    {
        $subject = $this->subject();

        $subject->setMeta(['traceparent' => '00-abc']);

        self::assertSame(['traceparent' => '00-abc'], $subject->getRequestMeta());
    }

    public function testSetMetaReplacesThePreviousValueRatherThanMergingIntoIt(): void
    {
        $subject = $this->subject();

        $subject->setMeta(['foo' => 'bar']);
        $subject->setMeta(['baz' => 'qux']);

        self::assertSame(['baz' => 'qux'], $subject->getRequestMeta());
    }
}
