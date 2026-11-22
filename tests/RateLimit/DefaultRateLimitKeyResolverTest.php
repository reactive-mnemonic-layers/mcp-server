<?php

namespace Alcedo\Rml\McpServer\Tests\RateLimit;

use Alcedo\Rml\McpServer\RateLimit\DefaultRateLimitKeyResolver;
use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;
use Alcedo\Rml\McpServer\RateLimit\RateLimitScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DefaultRateLimitKeyResolverTest extends TestCase
{
    private DefaultRateLimitKeyResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new DefaultRateLimitKeyResolver();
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
}
