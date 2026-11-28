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
     * resolvable object" a closure has always effectively been here. A method-derived
     * closure is assumed to wrap the tool's OWN method, exactly as an `[$object,
     * 'method']` pair has always been resolved to `$object`: a container that wraps
     * some shared, unrelated object's method (e.g. a dispatcher) should return a
     * closure literal instead, or that object's contracts will apply to the call.
     * Conversely, a closure literal re-bound to the tool (`Closure::bind(fn () => ...,
     * $tool)`) is NOT recognized as that tool: return `$tool` itself, a `[$tool,
     * 'method']` pair or `$tool->method(...)` for its contracts to apply.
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

    /**
     * Resolves the class behind a STATIC callable primitive, which has no instance for
     * {@see self::resolvePrimitiveObject()} to return: a `[ToolClass::class, 'method']`
     * pair, a `'ToolClass::method'` string, or a closure made from a static method
     * (`Closure::fromCallable([ToolClass::class, 'method'])` / `ToolClass::method(...)`).
     * Only class-level metadata (e.g. a {@see \Alcedo\Rml\McpServer\Attribute\RateLimit}
     * attribute) can be read from it -- instance contracts never apply without an
     * instance. A closure literal is excluded for the same reason it is in {@see
     * self::resolvePrimitiveObject()}: its scope is wherever it was written, not the tool.
     *
     * @param mixed $primitive The value resolved from the container.
     *
     * @return class-string|null The callable's class, or null when it has none.
     */
    private function resolvePrimitiveClass(mixed $primitive): ?string
    {
        if ($primitive instanceof \Closure) {
            $reflection = new \ReflectionFunction($primitive);
            if (str_starts_with($reflection->getName(), '{closure') || $reflection->getClosureThis() !== null) {
                return null;
            }

            // The CALLED class, not the scope (declaring) class: for
            // `ChildTool::run(...)` with `run` inherited from a base class, the scope is
            // the base class, which would skip ChildTool's own #[RateLimit].
            return ($reflection->getClosureCalledClass() ?? $reflection->getClosureScopeClass())?->getName();
        }

        // Only a genuine callable: a plain data value that merely contains '::', or an
        // array that happens to start with a class name, is not a static tool.
        if (!is_callable($primitive)) {
            return null;
        }

        if (is_string($primitive) && str_contains($primitive, '::')) {
            $primitive = explode('::', $primitive, 2);
        }

        if (is_array($primitive) && is_string($primitive[0] ?? null) && class_exists($primitive[0])) {
            return $primitive[0];
        }

        return null;
    }
}
