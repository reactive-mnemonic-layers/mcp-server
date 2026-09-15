<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Model\ResolvesPrimitiveObjectTrait;
use PHPUnit\Framework\TestCase;
use stdClass;

class ResolvesPrimitiveObjectTraitTest extends TestCase
{
    private function subject(): object
    {
        return new class {
            use ResolvesPrimitiveObjectTrait;

            public function resolve(mixed $primitive): ?object
            {
                return $this->resolvePrimitiveObject($primitive);
            }
        };
    }

    public function testReturnsThePrimitiveItselfWhenItIsAnObject(): void
    {
        $object = new stdClass();

        self::assertSame($object, $this->subject()->resolve($object));
    }

    public function testReturnsTheFirstElementOfACallablePair(): void
    {
        $object = new stdClass();

        self::assertSame($object, $this->subject()->resolve([$object, 'someMethod']));
    }

    public function testReturnsNullForAPlainArray(): void
    {
        self::assertNull($this->subject()->resolve(['not', 'an', 'object']));
    }

    public function testReturnsNullForAnEmptyArray(): void
    {
        self::assertNull($this->subject()->resolve([]));
    }

    public function testReturnsNullForAScalar(): void
    {
        self::assertNull($this->subject()->resolve('not-an-object'));
    }
}
