<?php

namespace Alcedo\Rml\McpServer\Tests\Utility;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Utility\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CacheTest extends TestCase
{
    /**
     * @return array<string, array{int, string}>
     */
    public static function validHintsProvider(): array
    {
        return [
            'zero ttl, public' => [0, 'public'],
            'zero ttl, private' => [0, 'private'],
            'positive ttl, public' => [60000, 'public'],
            'positive ttl, private' => [3_600_000, 'private'],
        ];
    }

    #[DataProvider('validHintsProvider')]
    public function testAcceptsValidHints(int $ttlMs, string $scope): void
    {
        $cache = new Cache($ttlMs, $scope);

        self::assertSame($ttlMs, $cache->ttlMs);
        self::assertSame($scope, $cache->scope);
        self::assertSame(['ttlMs' => $ttlMs, 'cacheScope' => $scope], $cache->jsonSerialize());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function negativeTtlProvider(): array
    {
        return [
            'minus one' => [-1],
            'minimum int' => [PHP_INT_MIN],
        ];
    }

    #[DataProvider('negativeTtlProvider')]
    public function testRejectsANegativeTtl(int $ttlMs): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache ttlMs: must be zero or positive');

        new Cache($ttlMs, 'public');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidScopeProvider(): array
    {
        return [
            'empty' => [''],
            'unknown' => ['shared'],
            'wrong case' => ['Public'],
            'surrounding whitespace' => [' private '],
        ];
    }

    #[DataProvider('invalidScopeProvider')]
    public function testRejectsAnInvalidScope(string $scope): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid cache scope: must be "public" or "private"');

        new Cache(0, $scope);
    }
}
