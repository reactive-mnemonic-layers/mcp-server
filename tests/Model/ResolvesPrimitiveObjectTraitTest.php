<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Model\ResolvesPrimitiveObjectTrait;
use Closure;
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

    public function testReturnsTheBoundInstanceOfAClosureInsteadOfTheClosureItself(): void
    {
        // A Closure::fromCallable([$object, 'method']) pair -- a common DI pattern a
        // ToolsContainer::get() implementation might return -- IS an object, so the
        // generic is_object() branch would otherwise return the closure itself
        // rather than $object, making RateLimitGuard::check() (the one caller this
        // matters most for) check "Closure" for SelfRateLimited/ProvideRateLimit/
        // #[RateLimit] instead of the tool's own class, silently discarding its
        // declared rate limit.
        $object = new ClosureBindableFixture();
        $closure = Closure::fromCallable([$object, 'method']);

        self::assertSame($object, $this->subject()->resolve($closure));
    }

    public function testReturnsNullForAClosureWithNoBoundInstance(): void
    {
        // A static closure (or one wrapping a plain function/static method) has no
        // $this to unwrap -- correctly treated the same as "no resolvable object",
        // since there is no instance to check SelfRateLimited/ProvideRateLimit
        // against or to read a class attribute from either way.
        $closure = static fn (): string => 'no bound instance';

        self::assertNull($this->subject()->resolve($closure));
    }

    public function testReturnsTheBoundInstanceOfAFirstClassCallable(): void
    {
        $object = new ClosureBindableFixture();

        self::assertSame($object, $this->subject()->resolve($object->method(...)));
    }

    public function testReturnsNullForAClosureLiteralBoundToAnUnrelatedObject(): void
    {
        // A non-static closure literal written inside some other object's method
        // (e.g. a ToolsContainer::get() returning `fn () => ...`) is bound to THAT
        // object, which is not the tool -- unwrapping it would apply the container's
        // own contracts/#[RateLimit] to every tool it serves.
        $closure = (new ClosureBindableFixture())->makeClosureLiteral();

        self::assertNull($this->subject()->resolve($closure));
    }
}

class ClosureBindableFixture
{
    public function method(): string
    {
        return 'ok';
    }

    public function makeClosureLiteral(): Closure
    {
        return fn (): string => $this->method();
    }
}
