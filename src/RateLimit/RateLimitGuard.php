<?php

namespace Alcedo\Rml\McpServer\RateLimit;

use Alcedo\Rml\McpServer\Attribute\RateLimit;
use Alcedo\Rml\McpServer\Contract\ProvideRateLimit;
use Alcedo\Rml\McpServer\Contract\RateLimiterStore;
use Alcedo\Rml\McpServer\Contract\RateLimitKeyResolver;
use Alcedo\Rml\McpServer\Contract\SelfRateLimited;
use Alcedo\Rml\McpServer\Exception\ValidationException;

/**
 * Resolves and enforces the effective rate limit for a "tools/call"
 * invocation, by the precedence order the MCP server applies: a
 * {@see SelfRateLimited} tool's own decision, then a {@see ProvideRateLimit}
 * tool's dynamic config, then a {@see RateLimit} attribute on the tool's
 * class, then the server's default, then unlimited.
 *
 * Injected into {@see \Alcedo\Rml\McpServer\Procedures\ToolsProcedure} as a
 * nullable dependency; when absent, rate limiting is off entirely with zero
 * overhead.
 */
final class RateLimitGuard
{
    /**
     * The cache is cleared outright, rather than evicted entry-by-entry, once it
     * reaches this many distinct tool classes — a simple safety valve against
     * unbounded growth in a long-running process (the persistent stdio loop, an
     * HTTP worker) if the host application registers tools under a large or
     * unbounded number of distinct classes (e.g. one generated per request).
     * {@see self::$attributeConfigCache}'s own size is checked against this
     * before every write, never consulted by anything else.
     */
    private const int ATTRIBUTE_CONFIG_CACHE_LIMIT = 1000;

    /**
     * @var array<class-string, RateLimitConfig|\Throwable|null> Memoizes {@see
     *      self::readAttributeConfig()} per tool class, since a {@see RateLimit} attribute's
     *      config (or, for a misconfigured one, the exception instantiating it throws) is
     *      invariant for a given class — re-reflecting and re-instantiating it on every
     *      single call to the same tool class would otherwise redo identical work on every
     *      "tools/call" invocation, including every call to a tool whose attribute is
     *      misconfigured: that is precisely the bad-deploy scenario where call volume is
     *      likely to spike, so the failure is cached and rethrown too, not just a successful
     *      resolution. Typed `\Throwable`, not the narrower {@see ValidationException} a
     *      misconfigured $limit/$burst/$interval raises (e.g. `#[RateLimit(0, 60)]`): a
     *      misconfigured $policy/$scope (e.g. a non-enum value, `#[RateLimit(5, 60, policy:
     *      "bogus")]`) fails `newInstance()`'s own type-checking with a bare `TypeError`
     *      instead, which a narrower catch would let escape this cache uncovered every time.
     *      Bounded by {@see self::ATTRIBUTE_CONFIG_CACHE_LIMIT}. Not `readonly`: a static
     *      property cannot be, even inside an otherwise-immutable class — the {@see
     *      self::$store} and {@see self::$keyResolver} dependencies below are marked
     *      individually instead of via a class-level `readonly` modifier for that reason.
     */
    private static array $attributeConfigCache = [];

    /**
     * Constructor method.
     *
     * @param RateLimiterStore $store The persistence backing every config-driven check
     *                                (i.e. every branch except {@see SelfRateLimited}).
     * @param RateLimitKeyResolver $keyResolver Builds the storage key for a config-driven check.
     */
    public function __construct(
        private readonly RateLimiterStore $store,
        private readonly RateLimitKeyResolver $keyResolver
    ) {
        // ...
    }

    /**
     * @param object|null $toolObject The tool instance resolved for this call, or null
     *                                 when it could not be resolved to an object (e.g. a
     *                                 plain closure), in which case only the server default
     *                                 can apply.
     * @param RateLimitContext $context The call being considered.
     * @param RateLimitConfig|null $serverDefault The server's default limit, consulted only
     *                                              when the tool declares none of its own.
     *
     * @return RateLimitStatus|null The outcome to enforce, or null when nothing in the
     *                              precedence chain applies (the call is unlimited).
     */
    public function check(
        ?object $toolObject,
        RateLimitContext $context,
        ?RateLimitConfig $serverDefault = null
    ): ?RateLimitStatus {
        if ($toolObject instanceof SelfRateLimited) {
            return $toolObject->checkRateLimit($context);
        }

        $config = $this->resolveConfig($toolObject, $context, $serverDefault);
        if ($config === null) {
            return null;
        }

        return $this->store->consume($this->keyResolver->resolve($context, $config->scope), $config);
    }

    /**
     * @param object|null $toolObject The tool instance resolved for this call, or null.
     * @param RateLimitContext $context The call being considered.
     * @param RateLimitConfig|null $serverDefault The server's default limit.
     *
     * @return RateLimitConfig|null The effective config, by precedence, or null when
     *                              nothing in the chain applies.
     */
    private function resolveConfig(
        ?object $toolObject,
        RateLimitContext $context,
        ?RateLimitConfig $serverDefault
    ): ?RateLimitConfig {
        if ($toolObject instanceof ProvideRateLimit) {
            $config = $toolObject->getRateLimit($context);
            if ($config !== null) {
                return $config;
            }
        }

        if ($toolObject !== null) {
            $attributeConfig = $this->readAttributeConfig($toolObject);
            if ($attributeConfig !== null) {
                return $attributeConfig;
            }
        }

        return $serverDefault;
    }

    /**
     * Walks from the tool's own class up through its parents, since {@see
     * \ReflectionClass::getAttributes()} only returns attributes declared directly
     * on the class it is reflecting, not ones inherited from a parent — a
     * {@see RateLimit} attribute on a base tool class would otherwise be invisible
     * for every subclass that does not redeclare it.
     *
     * @param object $toolObject The tool instance to read the attribute from.
     *
     * @return RateLimitConfig|null The attribute's config, or null when neither the
     *                              tool's class nor any of its parents carries a
     *                              {@see RateLimit} attribute.
     *
     * @throws \Throwable If a {@see RateLimit} attribute found on the class or one of its
     *                      parents is itself misconfigured -- a {@see ValidationException}
     *                      for a bad $limit/$burst/$interval (e.g. a non-positive $limit), or
     *                      a bare `TypeError` for a bad $policy/$scope (e.g. a non-enum
     *                      value) -- cached and rethrown on every subsequent call to the same
     *                      tool class, the same as a successful resolution is.
     */
    private function readAttributeConfig(object $toolObject): ?RateLimitConfig
    {
        $class = get_class($toolObject);
        if (array_key_exists($class, self::$attributeConfigCache)) {
            $cached = self::$attributeConfigCache[$class];
            if ($cached instanceof \Throwable) {
                throw $cached;
            }

            return $cached;
        }

        // The try/catch below wraps ONLY $attributes[0]->newInstance() -- not the whole
        // reflection walk (ReflectionClass construction, getAttributes(), the parent-class
        // loop) -- deliberately: that walk's own calls are not expected to fail for an
        // already-instantiated $toolObject's own class, so a transient failure there (e.g.
        // an autoloader hiccup) would otherwise get permanently memoized into
        // $attributeConfigCache as if it were a genuine, reproducible attribute
        // misconfiguration, and rethrown on every later call for the life of the cache
        // entry -- rather than surfacing once, uncached, the way a one-off transient
        // failure should.
        $config = null;
        $reflection = new \ReflectionClass($toolObject);
        do {
            $attributes = $reflection->getAttributes(RateLimit::class);
            if ($attributes !== []) {
                try {
                    $config = $attributes[0]->newInstance()->config;
                } catch (\Throwable $exception) {
                    // \Throwable, not just ValidationException: a misconfigured
                    // $limit/$burst/$interval fails RateLimitConfig's own constructor with a
                    // ValidationException, but a misconfigured $policy/$scope (a non-enum
                    // value) fails newInstance()'s own type-checking with a bare TypeError
                    // instead -- both are the identical bad-deploy, call-volume-spike
                    // scenario this cache exists to protect against, so neither shape of
                    // misconfiguration is left permanently uncached.
                    self::cacheAttributeConfig($class, $exception);

                    throw $exception;
                }

                break;
            }

            $reflection = $reflection->getParentClass();
        } while ($reflection !== false);

        self::cacheAttributeConfig($class, $config);

        return $config;
    }

    /**
     * @param class-string $class The tool class the resolved value applies to.
     * @param RateLimitConfig|\Throwable|null $value The value to memoize for it.
     *
     * @return void
     */
    private static function cacheAttributeConfig(string $class, RateLimitConfig|\Throwable|null $value): void
    {
        if (count(self::$attributeConfigCache) >= self::ATTRIBUTE_CONFIG_CACHE_LIMIT) {
            self::$attributeConfigCache = [];
        }

        self::$attributeConfigCache[$class] = $value;
    }
}
