<?php

namespace Alcedo\Rml\McpServer\RateLimit;

use Alcedo\Rml\McpServer\Attribute\RateLimit;
use Alcedo\Rml\McpServer\Contract\ProvideRateLimit;
use Alcedo\Rml\McpServer\Contract\RateLimiterStore;
use Alcedo\Rml\McpServer\Contract\RateLimitKeyResolver;
use Alcedo\Rml\McpServer\Contract\SelfRateLimited;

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
     * @var array<class-string, RateLimitConfig|null> Memoizes {@see self::readAttributeConfig()}
     *      per tool class, since a {@see RateLimit} attribute's config is invariant for a given
     *      class — re-reflecting and re-instantiating it on every single call to the same tool
     *      class would otherwise redo identical work on every "tools/call" invocation. Bounded
     *      by {@see self::ATTRIBUTE_CONFIG_CACHE_LIMIT}. Not `readonly`: a static property
     *      cannot be, even inside an otherwise-immutable class — the {@see self::$store} and
     *      {@see self::$keyResolver} dependencies below are marked individually instead of via
     *      a class-level `readonly` modifier for that reason.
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
     */
    private function readAttributeConfig(object $toolObject): ?RateLimitConfig
    {
        $class = get_class($toolObject);
        if (array_key_exists($class, self::$attributeConfigCache)) {
            return self::$attributeConfigCache[$class];
        }

        $config = null;
        $reflection = new \ReflectionClass($toolObject);
        do {
            $attributes = $reflection->getAttributes(RateLimit::class);
            if ($attributes !== []) {
                $config = $attributes[0]->newInstance()->config;
                break;
            }

            $reflection = $reflection->getParentClass();
        } while ($reflection !== false);

        if (count(self::$attributeConfigCache) >= self::ATTRIBUTE_CONFIG_CACHE_LIMIT) {
            self::$attributeConfigCache = [];
        }

        return self::$attributeConfigCache[$class] = $config;
    }
}
