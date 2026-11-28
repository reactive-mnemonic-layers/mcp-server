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

            public function resolveClass(mixed $primitive): ?string
            {
                return $this->resolvePrimitiveClass($primitive);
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
        $object = new ClosureBindableFixture();

        self::assertSame($object, $this->subject()->resolve([$object, 'method']));
    }

    public function testReturnsNullForAnObjectPairThatIsNotRunAsATool(): void
    {
        // Not callable at all -- returned as content, so its object is not the tool.
        self::assertNull($this->subject()->resolve([new stdClass(), 'someMethod']));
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

    public function testReturnsNullForAnObjectPairNamingALifecycleMethod(): void
    {
        self::assertNull($this->subject()->resolve([new ClosureBindableFixture(), '__construct']));
    }

    public function testResolvesAnInvokePairToItsObject(): void
    {
        $object = new ScalarInvokableFixture();

        self::assertSame($object, $this->subject()->resolve([$object, '__invoke']));
    }

    public function testResolvesALeadingBackslashClassPair(): void
    {
        self::assertSame(
            ClosureBindableFixture::class,
            $this->subject()->resolveClass(['\\' . ClosureBindableFixture::class, 'staticMethod'])
        );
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

    public static function staticCallableProvider(): array
    {
        return [
            'class-string pair' => [[ClosureBindableFixture::class, 'staticMethod']],
            'closure from a static method' => [Closure::fromCallable([ClosureBindableFixture::class, 'staticMethod'])],
            'first-class static callable' => [ClosureBindableFixture::staticMethod(...)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('staticCallableProvider')]
    public function testResolvesTheClassOfAStaticCallable(mixed $primitive): void
    {
        self::assertSame(ClosureBindableFixture::class, $this->subject()->resolveClass($primitive));
    }

    public static function noClassProvider(): array
    {
        return [
            'object' => [new ClosureBindableFixture()],
            'instance pair' => [[new ClosureBindableFixture(), 'method']],
            'bound method closure' => [Closure::fromCallable([new ClosureBindableFixture(), 'method'])],
            'static closure literal' => [ClosureBindableFixture::makeStaticClosureLiteral()],
            'plain function' => [strlen(...)],
            'unknown class pair' => [['No\\Such\\Klass', 'run']],
            'class pair reachable only via __callStatic' => [[CallStaticOnlyFixture::class, 'anything']],
            'class pair naming an instance method' => [[ClosureBindableFixture::class, 'method']],
            'abstract static method pair' => [[AbstractStaticFixture::class, 'run']],
            'relative parent:: name' => [[ClosureBindableFixture::class, 'parent::method']],
            'relative self class' => [['self', 'method']],
            'list content that is not a class name' => [['Hello world', 'second item']],
            'relative static class' => [['STATIC', 'call']],
            'relative parent class' => [['parent', 'run']],
            'non-string method name' => [[ClosureBindableFixture::class, 42]],
            'known class, no such method' => [[ClosureBindableFixture::class, 'noSuchMethod']],
            'data string containing ::' => ['See ' . ClosureBindableFixture::class . '::staticMethod for details'],
            'unknown class string' => ['No\\Such\\Klass::run'],
            'plain string' => ['strlen'],
            'callable Class::method string' => [ClosureBindableFixture::class . '::staticMethod'],
            'scalar' => [42],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('noClassProvider')]
    public function testResolvesNoClassForAnythingButAStaticCallable(mixed $primitive): void
    {
        self::assertNull($this->subject()->resolveClass($primitive));
    }
}

class ClosureBindableFixture
{
    public function __construct()
    {
    }

    public function method(): string
    {
        return 'ok';
    }

    public function makeClosureLiteral(): Closure
    {
        return fn (): string => $this->method();
    }

    public static function staticMethod(): string
    {
        return 'ok';
    }

    public static function makeStaticClosureLiteral(): Closure
    {
        return static fn (): string => self::staticMethod();
    }
}

class CallStaticOnlyFixture
{
    public static function __callStatic(string $name, array $arguments): string
    {
        return $name;
    }
}

abstract class AbstractStaticFixture
{
    abstract public static function run(): string;
}

class ScalarInvokableFixture
{
    public function __invoke(): string
    {
        return 'ok';
    }
}
