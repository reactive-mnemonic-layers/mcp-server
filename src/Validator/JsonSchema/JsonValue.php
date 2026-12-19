<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

/**
 * Compares JSON values.
 *
 * @internal
 */
final class JsonValue
{
    /**
     * @param mixed $value The decoded JSON value.
     *
     * @return string The same for equal values: neither the order of properties nor the notation
     *                of a number matters. An object equals the list that PHP cannot tell it from,
     *                such as `{}` and `[]`.
     */
    public static function key(mixed $value): string
    {
        return serialize(self::canonical($value));
    }

    /**
     * @param mixed $value The decoded JSON value.
     *
     * @return mixed
     */
    private static function canonical(mixed $value): mixed
    {
        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            return (int) $value;
        }
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        ksort($value, SORT_STRING);

        return array_map(self::canonical(...), $value);
    }
}
