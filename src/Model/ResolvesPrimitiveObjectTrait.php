<?php

namespace Alcedo\Rml\McpServer\Model;

/**
 * Resolves the object instance backing a value returned by a primitive's
 * container (a tool, prompt, or resource repository): the object itself,
 * the first element of a [$object, $method] callable pair, or the bound
 * `$this` of a `Closure`.
 */
trait ResolvesPrimitiveObjectTrait
{
    /**
     * A `Closure` is checked, and unwrapped, ahead of the generic `is_object()` branch
     * below -- a `Closure` IS an object, so that branch would otherwise return the
     * closure itself rather than the instance it is bound to. This matters beyond this
     * trait's own two direct uses ({@see \Alcedo\Rml\McpServer\Procedures\ToolsProcedure}'s
     * meta/schema handling): {@see \Alcedo\Rml\McpServer\RateLimit\RateLimitGuard::check()}
     * relies entirely on this method's result to check a tool's
     * {@see \Alcedo\Rml\McpServer\Contract\SelfRateLimited}/{@see
     * \Alcedo\Rml\McpServer\Contract\ProvideRateLimit} implementation and its
     * {@see \Alcedo\Rml\McpServer\Attribute\RateLimit} attribute -- a
     * `ToolsContainer::get()` implementation resolving a tool as
     * `Closure::fromCallable([$toolInstance, 'method'])` (a common DI pattern) would
     * otherwise make the closure's own class ("Closure", which never carries a
     * `#[RateLimit]` attribute) stand in for $toolInstance, silently discarding the
     * tool's own declared rate limit in favor of the server default or unlimited --
     * defeating the very precedence {@see RateLimitGuard}'s own docblock promises.
     * Only a closure made from a method is unwrapped this way: a closure literal is
     * bound to whatever object it was written inside (e.g. the container's own
     * `get()`), which is not the tool, so it resolves to null instead -- the same "no
     * resolvable object" a closure has always effectively been here.
     * `getClosureThis()` returns null for a closure with no bound instance (a static
     * closure, or one wrapping a plain function or static method) -- correctly treated
     * the same as "no resolvable object" below, since there is no instance to check
     * `SelfRateLimited`/`ProvideRateLimit` against or to read a class attribute from
     * (a class attribute inherently needs an instance to resolve to, in this codebase's
     * existing contracts) either way.
     *
     * @param mixed $primitive The value resolved from the container.
     *
     * @return object|null The primitive's object instance, or null when it is not an object.
     */
    private function resolvePrimitiveObject(mixed $primitive): ?object
    {
        if ($primitive instanceof \Closure) {
            $reflection = new \ReflectionFunction($primitive);

            // Only a closure created FROM a method (`Closure::fromCallable([$obj,
            // 'method'])` or `$obj->method(...)`) wraps $obj as the tool itself. A
            // closure literal (`fn () => ...` / `function () {...}`, reflected under a
            // `{closure...}` name) merely captures whatever `$this` it was written in --
            // typically the container or factory that built it -- so unwrapping it would
            // apply that unrelated object's contracts, schema and #[RateLimit] to the tool.
            if (str_starts_with($reflection->getName(), '{closure')) {
                return null;
            }

            return $reflection->getClosureThis();
        }

        if (is_object($primitive)) {
            return $primitive;
        } elseif (is_array($primitive) && is_object($primitive[0] ?? null)) {
            return $primitive[0];
        }

        return null;
    }
}
