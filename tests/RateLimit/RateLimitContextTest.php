<?php

namespace Alcedo\Rml\McpServer\Tests\RateLimit;

use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;
use PHPUnit\Framework\TestCase;

class RateLimitContextTest extends TestCase
{
    public function testForCallCarriesTheToolNameArgumentsAndMeta(): void
    {
        $context = RateLimitContext::forCall('search', ['q' => 'hello'], ['custom' => 'meta']);

        self::assertSame('search', $context->toolName);
        self::assertSame(['q' => 'hello'], $context->arguments);
        self::assertSame(['custom' => 'meta'], $context->meta);
        self::assertTrue($context->toolExists);
    }

    public function testForUnknownToolMarksToolExistsAsFalse(): void
    {
        $context = RateLimitContext::forUnknownTool('bogus', ['q' => 'hello'], ['custom' => 'meta']);

        self::assertSame('bogus', $context->toolName);
        self::assertSame(['q' => 'hello'], $context->arguments);
        self::assertSame(['custom' => 'meta'], $context->meta);
        self::assertFalse($context->toolExists);
    }

    public function testArgumentsHashIsDeterministicAndMemoized(): void
    {
        $first = RateLimitContext::forCall('search', ['q' => 'hello'], []);
        $second = RateLimitContext::forCall('search', ['q' => 'hello'], []);
        $third = RateLimitContext::forCall('search', ['q' => 'goodbye'], []);

        self::assertSame($first->argumentsHash(), $second->argumentsHash());
        self::assertNotSame($first->argumentsHash(), $third->argumentsHash());
        self::assertSame(hash('sha256', serialize(['q' => 'hello'])), $first->argumentsHash());
        // Calling it again must return the exact same (memoized) value.
        self::assertSame($first->argumentsHash(), $first->argumentsHash());
    }

    public function testArgumentsHashHandlesInvalidUtf8WithoutCollapsingTheHash(): void
    {
        // Unlike json_encode(), serialize() has no restriction on invalid UTF-8 --
        // it preserves the raw bytes exactly, so this never needs a fallback.
        $invalidUtf8 = RateLimitContext::forCall('search', ['q' => "\xC3\x28"], []);
        $empty = RateLimitContext::forCall('search', [], []);

        self::assertSame(hash('sha256', serialize(['q' => "\xC3\x28"])), $invalidUtf8->argumentsHash());
        self::assertNotSame($empty->argumentsHash(), $invalidUtf8->argumentsHash());
    }

    public function testArgumentsHashHandlesNanAndInfinityWithoutCollapsingTheHash(): void
    {
        // Unlike json_encode(), serialize() handles NAN/INF without issue.
        $withNan = RateLimitContext::forCall('search', ['x' => NAN], []);
        $withInf = RateLimitContext::forCall('search', ['x' => INF], []);

        self::assertSame(hash('sha256', serialize(['x' => NAN])), $withNan->argumentsHash());
        self::assertNotSame($withNan->argumentsHash(), $withInf->argumentsHash());
    }

    public function testArgumentsHashFallsBackToAFingerprintWhenSerializeFails(): void
    {
        // serialize() itself throws for a Closure ("Serialization of 'Closure' is
        // not allowed"), so argumentsHash() must fall through to its second,
        // never-throwing layer rather than letting that exception escape.
        $withClosure = RateLimitContext::forCall('search', ['callback' => static fn (): int => 1, 'q' => 'hello'], []);

        $hash = $withClosure->argumentsHash();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
    }

    public function testArgumentsHashFingerprintIsDeterministicAndDistinguishesNestedScalars(): void
    {
        $first = RateLimitContext::forCall('search', ['callback' => static fn (): int => 1, 'q' => 'hello'], []);
        $second = RateLimitContext::forCall('search', ['callback' => static fn (): int => 1, 'q' => 'hello'], []);
        $third = RateLimitContext::forCall('search', ['callback' => static fn (): int => 1, 'q' => 'goodbye'], []);

        self::assertSame($first->argumentsHash(), $second->argumentsHash());
        self::assertNotSame($first->argumentsHash(), $third->argumentsHash());
    }

    public function testArgumentsHashTerminatesForACircularArrayAlongsideAnUnserializableValue(): void
    {
        // serialize() handles a circular array on its own without failing -- it is
        // only reached here because the Closure next to the cycle makes serialize()
        // throw for an unrelated reason. Once reached, fingerprint()'s own recursion
        // into the cycle must still terminate on its own (via a bounded max depth,
        // since there is no identity to track for a plain array the way there would
        // be for an object), rather than recursing forever.
        $circular = ['callback' => static fn (): int => 1];
        $circular['self'] = &$circular;

        $hash = RateLimitContext::forCall('search', $circular, [])->argumentsHash();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
    }

    public function testArgumentsHashTerminatesQuicklyForABranchingStructureEvenWithinTheDepthBound(): void
    {
        // A depth bound alone does not bound total work: this branching structure
        // never exceeds a shallow depth, but doubles in node count every level
        // (built cheaply via PHP's own copy-on-write, but logically a tree with
        // millions of leaves well before the depth bound would ever trigger).
        // fingerprint()'s separate node-count bound must still terminate promptly.
        $branching = ['callback' => static fn (): int => 1];
        for ($i = 0; $i < 30; $i++) {
            $branching = [$branching, $branching];
        }

        $start = microtime(true);
        $hash = RateLimitContext::forCall('search', $branching, [])->argumentsHash();
        $elapsed = microtime(true) - $start;

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        self::assertLessThan(5.0, $elapsed);
    }

    public function testArgumentsHashTerminatesQuicklyForAWideFlatArrayOfScalarLeaves(): void
    {
        // A bound that only counted array nodes (as an earlier version of this
        // bound did) would miss this entirely: a single, non-nested array of
        // millions of scalar leaves never recurses deeply or branches, so every
        // visited value -- not just every array -- must count against the budget.
        $wide = array_fill(0, 2_000_000, 'leaf');
        $wide['callback'] = static fn (): int => 1;

        $start = microtime(true);
        $hash = RateLimitContext::forCall('search', $wide, [])->argumentsHash();
        $elapsed = microtime(true) - $start;

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        self::assertLessThan(5.0, $elapsed);
    }

    public function testFingerprintStopsIteratingAWideFlatArrayOnceItsNodeBudgetIsExhausted(): void
    {
        // The node-count bound alone does not stop the enclosing foreach in the
        // array branch of fingerprintRecursive() from still iterating over every
        // remaining top-level key once the budget is exhausted -- each individual
        // recursive call becomes a cheap O(1) budget-exceeded return, but the loop
        // itself kept going, so total work still scaled with the array's width, not
        // the fixed budget. Invoking the private fingerprint() method directly (the
        // same reflection-based approach RateLimitGuardTest already uses for its
        // own private/static internals) and counting the comma-separated segments
        // in its raw output proves the loop now stops at the budget: with the fix,
        // the segment count is bounded near FINGERPRINT_MAX_NODES regardless of how
        // far beyond it the array actually extends.
        $limit = (new \ReflectionClassConstant(RateLimitContext::class, 'FINGERPRINT_MAX_NODES'))->getValue();
        $wide = array_fill(0, $limit + 5_000, 'leaf');

        $fingerprint = (new \ReflectionMethod(RateLimitContext::class, 'fingerprint'))->invoke(null, $wide);
        $segmentCount = substr_count($fingerprint, ',') + 1;

        self::assertLessThanOrEqual($limit, $segmentCount);
    }

    public function testArgumentsHashIgnoresTheActualArgumentsForAnUnknownTool(): void
    {
        // The arguments of an unknown-tool probe are just as attacker-controlled as
        // the tool name itself -- varying them must not be able to manufacture a
        // fresh, individually-unthrottled counter the way varying the name alone
        // was already shown not to (see ToolOnlyRateLimitKeyResolverTest).
        $first = RateLimitContext::forUnknownTool('bogus', ['nonce' => 'one'], []);
        $second = RateLimitContext::forUnknownTool('bogus', ['nonce' => 'two'], []);

        self::assertSame($first->argumentsHash(), $second->argumentsHash());
    }
}
