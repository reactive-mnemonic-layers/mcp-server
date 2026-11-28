<?php

namespace Alcedo\Rml\McpServer\Tests\RateLimit;

use Alcedo\Rml\McpServer\Attribute\RateLimit as RateLimitAttribute;
use Alcedo\Rml\McpServer\Contract\ProvideRateLimit;
use Alcedo\Rml\McpServer\Contract\RateLimiterStore;
use Alcedo\Rml\McpServer\Contract\RateLimitKeyResolver;
use Alcedo\Rml\McpServer\Contract\SelfRateLimited;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\RateLimit\RateLimitConfig;
use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;
use Alcedo\Rml\McpServer\RateLimit\RateLimitGuard;
use Alcedo\Rml\McpServer\RateLimit\RateLimitScope;
use Alcedo\Rml\McpServer\RateLimit\RateLimitStatus;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RateLimitGuardTest extends TestCase
{
    private RateLimiterStore&MockObject $store;

    private RateLimitKeyResolver&MockObject $keyResolver;

    private RateLimitGuard $guard;

    private RateLimitContext $context;

    protected function setUp(): void
    {
        $this->store = $this->createMock(RateLimiterStore::class);
        $this->keyResolver = $this->createMock(RateLimitKeyResolver::class);
        $this->guard = new RateLimitGuard($this->store, $this->keyResolver);
        $this->context = RateLimitContext::forCall('search', [], []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCheckShortCircuitsForASelfRateLimitedTool(): void
    {
        $status = new RateLimitStatus(true, 1, 2);
        $tool = new SelfRateLimitedToolFixture($status);

        $result = $this->guard->check($tool, $this->context);

        self::assertSame($status, $result);
    }

    public function testCheckUsesAProvideRateLimitToolsConfig(): void
    {
        $config = new RateLimitConfig(5, 60, scope: RateLimitScope::PER_TOOL);
        $tool = new ProvideRateLimitToolFixture($config);
        $status = new RateLimitStatus(true, 4, 5);

        $this->keyResolver->expects(self::once())
            ->method('resolve')
            ->with($this->context, RateLimitScope::PER_TOOL)
            ->willReturn('tool:search');
        $this->store->expects(self::once())
            ->method('consume')
            ->with('tool:search', $config)
            ->willReturn($status);

        $result = $this->guard->check($tool, $this->context);

        self::assertSame($status, $result);
    }

    public function testCheckFallsBackToTheAttributeWhenProvideRateLimitReturnsNull(): void
    {
        $tool = new ProvideRateLimitToolFixture(null);
        $status = new RateLimitStatus(true, 4, 5);

        $this->keyResolver->expects(self::once())->method('resolve')->willReturn('tool:search');
        $this->store->expects(self::once())
            ->method('consume')
            ->with(
                'tool:search',
                self::callback(fn (RateLimitConfig $config): bool => $config->limit === 10)
            )
            ->willReturn($status);

        $result = $this->guard->check($tool, $this->context);

        self::assertSame($status, $result);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCheckReturnsNullWhenToolHasNoProvideRateLimitOrAttributeAndNoServerDefault(): void
    {
        $tool = new PlainToolFixture();

        $result = $this->guard->check($tool, $this->context);

        self::assertNull($result);
    }

    public function testCheckFallsBackToTheServerDefaultWhenTheToolDeclaresNothing(): void
    {
        $tool = new PlainToolFixture();
        $serverDefault = new RateLimitConfig(20, 'hour', scope: RateLimitScope::GLOBAL);
        $status = new RateLimitStatus(true, 19, 20);

        $this->keyResolver->expects(self::once())
            ->method('resolve')
            ->with($this->context, RateLimitScope::GLOBAL)
            ->willReturn('global');
        $this->store->expects(self::once())
            ->method('consume')
            ->with('global', $serverDefault)
            ->willReturn($status);

        $result = $this->guard->check($tool, $this->context, $serverDefault);

        self::assertSame($status, $result);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testConstructorDefaultsToTheToolOnlyKeyResolver(): void
    {
        $status = new RateLimitStatus(true, 4, 5);
        $store = $this->createMock(RateLimiterStore::class);
        $store->expects(self::once())->method('consume')->with('tool:search')->willReturn($status);

        self::assertSame($status, (new RateLimitGuard($store))->check(AttributedBaseToolFixture::class, $this->context));
    }

    public function testCheckReadsTheAttributeFromAClassStringForAStaticCallableTool(): void
    {
        $status = new RateLimitStatus(true, 4, 5);
        $this->keyResolver->expects(self::once())->method('resolve')->willReturn('tool:search');
        $this->store->expects(self::once())
            ->method('consume')
            ->with('tool:search', self::callback(fn (RateLimitConfig $config): bool => $config->limit === 5))
            ->willReturn($status);

        self::assertSame($status, $this->guard->check(AttributedBaseToolFixture::class, $this->context));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCheckReturnsNullWhenTheToolObjectIsNullAndNoServerDefault(): void
    {
        self::assertNull($this->guard->check(null, $this->context));
    }

    public function testCheckUsesTheServerDefaultWhenTheToolObjectIsNull(): void
    {
        $serverDefault = new RateLimitConfig(1, 60);
        $status = new RateLimitStatus(false, 0, 1, 30, 1_700_000_000);
        $this->keyResolver->expects(self::once())->method('resolve')->willReturn('tool:search');
        $this->store->expects(self::once())->method('consume')->willReturn($status);

        $result = $this->guard->check(null, $this->context, $serverDefault);

        self::assertSame($status, $result);
    }

    public function testCheckReadsARateLimitAttributeDeclaredOnAParentClass(): void
    {
        // ReflectionClass::getAttributes() only returns attributes declared
        // directly on the reflected class, not inherited ones — readAttributeConfig()
        // must walk up the parent chain itself.
        $tool = new AttributedBaseToolSubclassFixture();
        $status = new RateLimitStatus(true, 4, 5);

        $this->keyResolver->expects(self::once())->method('resolve')->willReturn('tool:search');
        $this->store->expects(self::once())
            ->method('consume')
            ->with('tool:search', self::callback(fn (RateLimitConfig $config): bool => $config->limit === 5))
            ->willReturn($status);

        $result = $this->guard->check($tool, $this->context);

        self::assertSame($status, $result);
    }

    public function testCheckReadsARateLimitAttributeDeclaredOnAnImplementedInterface(): void
    {
        // #[Attribute(Attribute::TARGET_CLASS)] -- RateLimit's own target -- is valid
        // on an `interface` declaration just as much as a `class` one, and
        // getAttributes()/getParentClass() never reach an interface at all (it is not
        // part of the class/parent-class chain) -- readAttributeConfig() must fall
        // back to the tool's own getInterfaces() once that whole walk finds nothing.
        $tool = new AttributedInterfaceImplementingToolFixture();
        $status = new RateLimitStatus(true, 4, 5);

        $this->keyResolver->expects(self::once())->method('resolve')->willReturn('tool:search');
        $this->store->expects(self::once())
            ->method('consume')
            ->with('tool:search', self::callback(fn (RateLimitConfig $config): bool => $config->limit === 5))
            ->willReturn($status);

        $result = $this->guard->check($tool, $this->context);

        self::assertSame($status, $result);
    }

    public function testCheckPrefersAClassOrParentAttributeOverAnInterfaceOne(): void
    {
        // The class/parent-class walk must still take precedence over an interface's
        // attribute, the same way a class's own attribute already takes precedence
        // over its parent's -- the interface fallback only ever applies once the
        // whole class/parent walk comes up empty.
        $tool = new AttributedClassImplementingAnAttributedInterfaceToolFixture();
        $status = new RateLimitStatus(true, 1, 2);

        $this->keyResolver->expects(self::once())->method('resolve')->willReturn('tool:search');
        $this->store->expects(self::once())
            ->method('consume')
            ->with('tool:search', self::callback(fn (RateLimitConfig $config): bool => $config->limit === 2))
            ->willReturn($status);

        $result = $this->guard->check($tool, $this->context);

        self::assertSame($status, $result);
    }

    public function testCheckResolvesTheFirstMatchingInterfaceWhenATwoImplementTwoDifferentlyConfiguredOnes(): void
    {
        // A deliberate, documented precedence rule -- the same "first match wins"
        // resolution already applied, without comment, to multiple attributes on one
        // single class/interface -- not an oversight: ReflectionClass::getInterfaces()'s
        // own order is deterministic (declaration order) for a given class, so this is
        // reproducible, not arbitrary, the same way a class's own attribute already
        // takes precedence over its parent's.
        $tool = new TwoAttributedInterfacesToolFixture();
        $status = new RateLimitStatus(true, 4, 5);

        $this->keyResolver->expects(self::once())->method('resolve')->willReturn('tool:search');
        $this->store->expects(self::once())
            ->method('consume')
            ->with('tool:search', self::callback(fn (RateLimitConfig $config): bool => $config->limit === 5))
            ->willReturn($status);

        $result = $this->guard->check($tool, $this->context);

        self::assertSame($status, $result);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadAttributeConfigCachesAndRethrowsAMisconfiguredAttributesException(): void
    {
        // Before the fix, the cache-write line was never reached on this path (the
        // exception propagates out of readAttributeConfig() first), so the
        // memoization this cache exists for never applied to a misconfigured
        // attribute -- every single call to the tool re-ran reflection and
        // re-attempted attribute instantiation. Asserting the SAME exception
        // instance comes back both times is what proves the second call did not
        // redo that work: a fresh attempt would construct a brand new exception.
        $tool = new MisconfiguredAttributeToolFixture();

        try {
            $this->guard->check($tool, $this->context);
            self::fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $first) {
        }

        try {
            $this->guard->check($tool, $this->context);
            self::fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $second) {
        }

        self::assertSame($first, $second);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadAttributeConfigCachesAndRethrowsATypeErrorFromAMisconfiguredPolicyOrScope(): void
    {
        // A misconfigured $limit/$burst/$interval (the test above) fails inside
        // RateLimitConfig's own constructor with a ValidationException, but a
        // misconfigured $policy/$scope (a non-enum value) fails newInstance()'s own
        // type-checking with a bare TypeError instead -- before the fix, the catch
        // block only caught ValidationException, so this shape of misconfiguration
        // was never cached, unlike the other one. Same proof as above: the SAME
        // exception instance coming back twice shows the second call did not redo
        // the reflection/instantiation work.
        $tool = new MisconfiguredPolicyAttributeToolFixture();

        try {
            $this->guard->check($tool, $this->context);
            self::fail('Expected TypeError was not thrown.');
        } catch (\TypeError $first) {
        }

        try {
            $this->guard->check($tool, $this->context);
            self::fail('Expected TypeError was not thrown.');
        } catch (\TypeError $second) {
        }

        self::assertSame($first, $second);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadAttributeConfigCacheResetsOnceItReachesItsLimit(): void
    {
        $cacheProperty = new \ReflectionProperty(RateLimitGuard::class, 'attributeConfigCache');
        $original = $cacheProperty->getValue();

        try {
            $limit = (new \ReflectionClassConstant(RateLimitGuard::class, 'ATTRIBUTE_CONFIG_CACHE_LIMIT'))
                ->getValue();
            $cacheProperty->setValue(null, array_fill_keys(
                array_map(static fn (int $i): string => 'Fixture\\Fake' . $i, range(1, $limit)),
                null
            ));

            $this->guard->check(new PlainToolFixture(), $this->context);

            $cache = $cacheProperty->getValue();
            self::assertCount(1, $cache);
            self::assertArrayHasKey(PlainToolFixture::class, $cache);
        } finally {
            $cacheProperty->setValue(null, $original);
        }
    }
}

class SelfRateLimitedToolFixture implements SelfRateLimited
{
    public function __construct(private RateLimitStatus $status)
    {
    }

    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        return $this->status;
    }
}

#[RateLimitAttribute(10, 60)]
class ProvideRateLimitToolFixture implements ProvideRateLimit
{
    public function __construct(private ?RateLimitConfig $config)
    {
    }

    public function getRateLimit(RateLimitContext $context): ?RateLimitConfig
    {
        return $this->config;
    }
}

class PlainToolFixture
{
}

#[RateLimitAttribute(5, 60)]
class AttributedBaseToolFixture
{
}

class AttributedBaseToolSubclassFixture extends AttributedBaseToolFixture
{
}

#[RateLimitAttribute(5, 60)]
interface AttributedRateLimitInterfaceFixture
{
}

class AttributedInterfaceImplementingToolFixture implements AttributedRateLimitInterfaceFixture
{
}

#[RateLimitAttribute(2, 60)]
class AttributedClassImplementingAnAttributedInterfaceToolFixture implements AttributedRateLimitInterfaceFixture
{
}

#[RateLimitAttribute(7, 60)]
interface SecondAttributedRateLimitInterfaceFixture
{
}

class TwoAttributedInterfacesToolFixture implements
    AttributedRateLimitInterfaceFixture,
    SecondAttributedRateLimitInterfaceFixture
{
}

#[RateLimitAttribute(0, 60)]
class MisconfiguredAttributeToolFixture
{
}

/** @phpstan-ignore-next-line argument.type (deliberately invalid at runtime, not compile time) */
#[RateLimitAttribute(5, 60, policy: 'bogus')]
class MisconfiguredPolicyAttributeToolFixture
{
}
