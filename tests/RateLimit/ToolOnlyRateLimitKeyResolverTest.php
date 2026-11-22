<?php

namespace Alcedo\Rml\McpServer\Tests\RateLimit;

use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;
use Alcedo\Rml\McpServer\RateLimit\RateLimitScope;
use Alcedo\Rml\McpServer\RateLimit\ToolOnlyRateLimitKeyResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ToolOnlyRateLimitKeyResolverTest extends TestCase
{
    private ToolOnlyRateLimitKeyResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new ToolOnlyRateLimitKeyResolver();
    }

    public function testResolveReturnsAConstantKeyForGlobalScope(): void
    {
        $context = RateLimitContext::forCall('search', [], []);

        self::assertSame('global', $this->resolver->resolve($context, RateLimitScope::GLOBAL));
    }

    public static function toolScopedProvider(): array
    {
        return [
            'per_tool' => [RateLimitScope::PER_TOOL],
            'per_client' => [RateLimitScope::PER_CLIENT],
            'per_tool_client' => [RateLimitScope::PER_TOOL_CLIENT],
            'per_identity' => [RateLimitScope::PER_IDENTITY],
        ];
    }

    #[DataProvider('toolScopedProvider')]
    public function testResolveCollapsesEveryOtherScopeToAToolOnlyKey(RateLimitScope $scope): void
    {
        $context = RateLimitContext::forCall('search', [], []);

        self::assertSame('tool:search', $this->resolver->resolve($context, $scope));
    }

    public function testResolveDistinguishesDifferentTools(): void
    {
        $search = RateLimitContext::forCall('search', [], []);
        $summarize = RateLimitContext::forCall('summarize', [], []);

        self::assertNotSame(
            $this->resolver->resolve($search, RateLimitScope::PER_TOOL),
            $this->resolver->resolve($summarize, RateLimitScope::PER_TOOL)
        );
    }

    #[DataProvider('toolScopedProvider')]
    public function testResolveNeverKeysByAnUnverifiedToolNameRegardlessOfScope(RateLimitScope $scope): void
    {
        // Two distinct, attacker-chosen, made-up tool names must collapse to the
        // SAME key when the tool does not exist -- varying the name must not be
        // able to manufacture a fresh, individually-unthrottled counter.
        $first = RateLimitContext::forUnknownTool('totally-made-up-name-one', [], []);
        $second = RateLimitContext::forUnknownTool('totally-made-up-name-two', [], []);

        self::assertSame('unknown-tool', $this->resolver->resolve($first, $scope));
        self::assertSame(
            $this->resolver->resolve($first, $scope),
            $this->resolver->resolve($second, $scope)
        );
    }

    public function testResolveNeverKeysByAnUnverifiedToolNameEvenForGlobalScope(): void
    {
        $context = RateLimitContext::forUnknownTool('bogus', [], []);

        self::assertSame('unknown-tool', $this->resolver->resolve($context, RateLimitScope::GLOBAL));
    }
}
