<?php

namespace Alcedo\Rml\McpServer\Model;

/**
 * Resolves the object instance backing a value returned by a primitive's
 * container (a tool, prompt, or resource repository): the object itself,
 * or the first element of a [$object, $method] callable pair.
 */
trait ResolvesPrimitiveObjectTrait
{
    /**
     * @param mixed $primitive The value resolved from the container.
     *
     * @return object|null The primitive's object instance, or null when it is not an object.
     */
    private function resolvePrimitiveObject(mixed $primitive): ?object
    {
        if (is_object($primitive)) {
            return $primitive;
        } elseif (is_array($primitive) && is_object($primitive[0] ?? null)) {
            return $primitive[0];
        }

        return null;
    }
}
