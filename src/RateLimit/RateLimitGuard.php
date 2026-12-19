<?php

namespace Alcedo\Rml\McpServer\RateLimit;

use Alcedo\Rml\McpServer\RateLimit\RateLimit;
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

    private readonly RateLimitKeyResolver $keyResolver;

    /**
     * Constructor method.
     *
     * @param RateLimiterStore $store The persistence backing every config-driven check
     *                                (i.e. every branch except {@see SelfRateLimited}).
     * @param RateLimitKeyResolver|null $keyResolver Builds the storage key for a
     *                                              config-driven check; defaults to
     *                                              {@see ToolOnlyRateLimitKeyResolver}.
     */
    public function __construct(
        private readonly RateLimiterStore $store,
        ?RateLimitKeyResolver $keyResolver = null
    ) {
        $this->keyResolver = $keyResolver ?? new ToolOnlyRateLimitKeyResolver();
    }

    /**
     * @param object|class-string|null $toolObject The tool instance resolved for this
     *                                 call; or, for a static callable with no instance,
     *                                 its class (only its {@see RateLimit} attribute can
     *                                 apply then, never an instance contract); or null when
     *                                 neither could be resolved (e.g. a closure literal),
     *                                 in which case only the server default can apply.
     * @param RateLimitContext $context The call being considered.
     * @param RateLimitConfig|null $serverDefault The server's default limit, consulted only
     *                                              when the tool declares none of its own.
     *
     * @return RateLimitStatus|null The outcome to enforce, or null when nothing in the
     *                              precedence chain applies (the call is unlimited).
     */
    public function check(
        object|string|null $toolObject,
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
     * @param object|class-string|null $toolObject The tool instance or class resolved
     *                                              for this call, or null.
     * @param RateLimitContext $context The call being considered.
     * @param RateLimitConfig|null $serverDefault The server's default limit.
     *
     * @return RateLimitConfig|null The effective config, by precedence, or null when
     *                              nothing in the chain applies.
     */
    private function resolveConfig(
        object|string|null $toolObject,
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
     * for every subclass that does not redeclare it. Only once that whole walk finds
     * nothing does it fall back to the tool's implemented interfaces (in the order
     * {@see \ReflectionClass::getInterfaces()} returns them): `#[Attribute(Attribute::TARGET_CLASS)]`
     * -- `RateLimit`'s own target -- is valid on an `interface` declaration just as
     * much as a `class` one, and nothing about that stops a developer from
     * reasonably writing `#[RateLimit(5, 60)] interface RateLimitedTool {}` and
     * expecting every implementing class to inherit it the same way a base class's
     * own attribute is already inherited above -- confirmed empirically that this
     * was previously invisible to this method entirely (an interface is not part of
     * the parent-class chain `getParentClass()` walks).
     *
     * @param object|class-string $toolObject The tool instance, or class, to read the
     *                                         attribute from.
     *
     * @return RateLimitConfig|null The attribute's config, or null when neither the
     *                              tool's class, any of its parents, nor any interface
     *                              it implements carries a {@see RateLimit} attribute.
     *
     * @throws \Throwable If a {@see RateLimit} attribute found is itself misconfigured --
     *                      a {@see ValidationException} for a bad $limit/$burst/$interval
     *                      (e.g. a non-positive $limit), or a bare `TypeError` for a bad
     *                      $policy/$scope (e.g. a non-enum value) -- cached and rethrown on
     *                      every subsequent call to the same tool class, the same as a
     *                      successful resolution is.
     */
    private function readAttributeConfig(object|string $toolObject): ?RateLimitConfig
    {
        $class = is_object($toolObject) ? get_class($toolObject) : $toolObject;
        if (array_key_exists($class, self::$attributeConfigCache)) {
            $cached = self::$attributeConfigCache[$class];
            if ($cached instanceof \Throwable) {
                throw $cached;
            }

            return $cached;
        }

        $reflection = new \ReflectionClass($toolObject);
        $config = $this->findRateLimitAttributeConfig($reflection, $class);

        self::cacheAttributeConfig($class, $config);

        return $config;
    }

    /**
     * When a tool implements two or more interfaces that each carry a {@see RateLimit}
     * attribute with a different config, the first one {@see \ReflectionClass::getInterfaces()}
     * returns wins -- the same "first match wins" resolution already applied, without
     * comment, to multiple attributes on one single class/interface (`$attributes[0]`
     * a few lines below). This is a deliberate, if silent, precedence rule, not an
     * oversight: detecting and rejecting the ambiguity instead would make this one
     * case behave inconsistently with that already-accepted sibling case for no
     * clear benefit, and {@see \ReflectionClass::getInterfaces()}'s own order is
     * deterministic (declaration order) for a given class, not arbitrary.
     *
     * @param \ReflectionClass $reflection The tool's own class, to walk up and inspect
     *                                      the interfaces of.
     * @param class-string $class The tool's own class, to cache a misconfiguration
     *                             failure against.
     *
     * @return RateLimitConfig|null The attribute's config, or null when nothing in the
     *                              class, its parents, or its interfaces carries one.
     */
    private function findRateLimitAttributeConfig(\ReflectionClass $reflection, string $class): ?RateLimitConfig
    {
        $walked = $reflection;
        do {
            $attributes = $walked->getAttributes(RateLimit::class);
            if ($attributes !== []) {
                return $this->instantiateRateLimitAttribute($attributes[0], $class);
            }

            $walked = $walked->getParentClass();
        } while ($walked !== false);

        foreach ($reflection->getInterfaces() as $interface) {
            $attributes = $interface->getAttributes(RateLimit::class);
            if ($attributes !== []) {
                return $this->instantiateRateLimitAttribute($attributes[0], $class);
            }
        }

        return null;
    }

    /**
     * @param \ReflectionAttribute $attribute The already-located {@see RateLimit} attribute.
     * @param class-string $class The tool's own class, to cache a misconfiguration
     *                             failure against.
     *
     * @return RateLimitConfig The instantiated attribute's config.
     *
     * @throws \Throwable If instantiating it fails -- see {@see self::readAttributeConfig()}.
     */
    private function instantiateRateLimitAttribute(\ReflectionAttribute $attribute, string $class): RateLimitConfig
    {
        // This is the ONLY call, of everything readAttributeConfig()/this method chain
        // does with Reflection, wrapped in a try/catch -- deliberately: the reflection
        // walk itself (ReflectionClass construction, getAttributes(), the parent-class
        // and interface loops) is not expected to fail for an already-instantiated
        // $toolObject's own class, so a transient failure there (e.g. an autoloader
        // hiccup) would otherwise get permanently memoized into $attributeConfigCache
        // as if it were a genuine, reproducible attribute misconfiguration, and
        // rethrown on every later call for the life of the cache entry -- rather than
        // surfacing once, uncached, the way a one-off transient failure should.
        try {
            return $attribute->newInstance()->config;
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
