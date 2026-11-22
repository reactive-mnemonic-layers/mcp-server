<?php

namespace Alcedo\Rml\McpServer\Tests\RateLimit;

use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;
use PHPUnit\Framework\TestCase;

class RateLimitContextTest extends TestCase
{
    public function testConstructorAssignsEveryProperty(): void
    {
        $context = new RateLimitContext('search', ['q' => 'hello'], ['custom' => 'meta']);

        self::assertSame('search', $context->toolName);
        self::assertSame(['q' => 'hello'], $context->arguments);
        self::assertSame(['custom' => 'meta'], $context->meta);
        self::assertTrue($context->toolExists);
    }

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
        self::assertSame(hash('sha256', json_encode(['q' => 'hello'])), $first->argumentsHash());
        // Calling it again must return the exact same (memoized) value.
        self::assertSame($first->argumentsHash(), $first->argumentsHash());
    }

    public function testArgumentsHashSubstitutesInvalidUtf8RatherThanCollapsingTheHash(): void
    {
        $invalidUtf8 = RateLimitContext::forCall('search', ['q' => "\xC3\x28"], []);
        $empty = RateLimitContext::forCall('search', [], []);

        self::assertNotSame(hash('sha256', ''), $invalidUtf8->argumentsHash());
        self::assertNotSame($empty->argumentsHash(), $invalidUtf8->argumentsHash());
    }

    public function testArgumentsHashFallsBackToSerializeWhenJsonEncodingFailsEntirely(): void
    {
        $withNan = RateLimitContext::forCall('search', ['x' => NAN], []);
        $withInf = RateLimitContext::forCall('search', ['x' => INF], []);

        self::assertSame(hash('sha256', serialize(['x' => NAN])), $withNan->argumentsHash());
        self::assertNotSame($withNan->argumentsHash(), $withInf->argumentsHash());
    }

    public function testArgumentsHashFallsBackToAFingerprintWhenEvenSerializeFails(): void
    {
        // json_encode() fails on NAN; a bare Closure actually encodes fine (as
        // "{}"), but serialize() throws for it ("Serialization of 'Closure' is not
        // allowed") -- combining both forces every layer to fail in turn, so
        // argumentsHash() must fall through to its third, never-throwing layer
        // rather than letting serialize()'s exception escape.
        $withClosure = RateLimitContext::forCall(
            'search',
            ['x' => NAN, 'callback' => static fn (): int => 1, 'q' => 'hello'],
            []
        );

        $hash = $withClosure->argumentsHash();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
    }

    public function testArgumentsHashFingerprintIsDeterministicAndDistinguishesNestedScalars(): void
    {
        $first = RateLimitContext::forCall(
            'search',
            ['x' => NAN, 'callback' => static fn (): int => 1, 'q' => 'hello'],
            []
        );
        $second = RateLimitContext::forCall(
            'search',
            ['x' => NAN, 'callback' => static fn (): int => 1, 'q' => 'hello'],
            []
        );
        $third = RateLimitContext::forCall(
            'search',
            ['x' => NAN, 'callback' => static fn (): int => 1, 'q' => 'goodbye'],
            []
        );

        self::assertSame($first->argumentsHash(), $second->argumentsHash());
        self::assertNotSame($first->argumentsHash(), $third->argumentsHash());
    }
}
