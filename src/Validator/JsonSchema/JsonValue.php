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
     * Compares without looking at more of the second value than the first one has, so that a
     * large value costs nothing when it is compared with a small one.
     *
     * @param string $key The {@see self::key()} of a value.
     * @param mixed $value The decoded JSON value to compare it with.
     *
     * @return bool
     */
    public static function matches(string $key, mixed $value): bool
    {
        return self::equalsCanonical(unserialize($key, ['allowed_classes' => false]), $value);
    }

    /**
     * @param mixed $canonical The canonical form of a value.
     * @param mixed $value The decoded JSON value to compare it with.
     *
     * @return bool
     */
    private static function equalsCanonical(mixed $canonical, mixed $value): bool
    {
        if (!is_array($value) && !is_object($value)) {
            return $canonical === self::canonical($value);
        }

        $value = (array) $value;
        if (!is_array($canonical) || count($canonical) !== count($value)) {
            return false;
        }
        foreach ($canonical as $name => $part) {
            if (!array_key_exists($name, $value) || !self::equalsCanonical($part, $value[$name])) {
                return false;
            }
        }

        return true;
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
