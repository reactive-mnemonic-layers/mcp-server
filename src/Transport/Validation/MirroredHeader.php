<?php

namespace Alcedo\Rml\McpServer\Transport\Validation;

use Alcedo\Rml\McpServer\Exception\HeaderMismatchException;

/**
 * Reads and compares the values of the headers that repeat a value of the request body,
 * `Mcp-Name` and `Mcp-Param-*`, by the "Value Encoding" rules of the MCP specification.
 *
 * @internal
 */
final class MirroredHeader
{
    /**
     * Finds the parameters that a tool's input schema has clients repeat in a header, with
     * its `x-mcp-header` annotation. Only `properties` are followed, as the specification
     * defines: an annotation anywhere else (in `items`, `oneOf`, `$ref` and so on), or one
     * that is not a valid header name, makes clients reject the whole tool.
     *
     * @param array $schema The input schema, or a part of it.
     * @param array<int|string> $path The property path that leads to this part.
     *
     * @return array<array{string, array<int|string>}> The header name and the property path
     *                                                 of each annotated parameter.
     */
    public static function annotatedParameters(array $schema, array $path = []): array
    {
        $found = [];
        $properties = $schema['properties'] ?? [];
        foreach (is_array($properties) ? $properties : [] as $name => $property) {
            if (!is_array($property)) {
                continue;
            }
            $propertyPath = [...$path, $name];
            $annotation = $property['x-mcp-header'] ?? null;
            if (is_string($annotation) && preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $annotation) === 1) {
                $found[] = ['Mcp-Param-' . $annotation, $propertyPath];
            }
            array_push($found, ...self::annotatedParameters($property, $propertyPath));
        }

        return $found;
    }

    /**
     * Decodes a header value: `=?base64?…?=` stands for any text that a header cannot hold
     * as it is, and everything else for itself.
     *
     * @param string $header The name of the header, for the error.
     * @param string $value The value as received.
     *
     * @return string The value that was meant, always valid UTF-8.
     *
     * @throws HeaderMismatchException If the value has characters that must be encoded, or
     *                                 is not encoded correctly.
     */
    public static function decode(string $header, string $value): string
    {
        if (preg_match('/^[\x20-\x7E\t]*$/D', $value) !== 1) {
            throw HeaderMismatchException::forMalformedValue($header);
        }
        if (preg_match('/^=\?base64\?(.*)\?=$/D', $value, $matches) !== 1) {
            return $value;
        }

        // Encoding it again finds what PHP's decoder tolerates, such as missing padding.
        $decoded = base64_decode($matches[1], true);
        if ($decoded === false || base64_encode($decoded) !== $matches[1] || preg_match('//u', $decoded) !== 1) {
            throw HeaderMismatchException::forMalformedValue($header);
        }

        return $decoded;
    }

    /**
     * Compares a decoded `Mcp-Param-*` value with the argument in the body. Numbers are compared as
     * numbers, so that `42.0` equals `42`.
     *
     * @param string $headerValue The decoded header value.
     * @param mixed $bodyValue The decoded JSON value.
     *
     * @return bool Always false for a body value that a header cannot repeat, such as a list.
     */
    public static function matches(string $headerValue, mixed $bodyValue): bool
    {
        return match (true) {
            is_string($bodyValue) => $headerValue === $bodyValue,
            is_bool($bodyValue) => $headerValue === ($bodyValue ? 'true' : 'false'),
            // Compared digit by digit: as floats, large integers that differ would be equal.
            is_int($bodyValue) => self::integer($headerValue) === (string) $bodyValue,
            is_float($bodyValue) => preg_match('/^-?\d+(\.\d+)?$/D', $headerValue) === 1
                && (float) $headerValue === $bodyValue,
            default => false,
        };
    }

    /**
     * @param string $value A decimal number.
     *
     * @return string|null The number without leading zeros and an empty fraction, or null if
     *                     it is not an integer.
     */
    private static function integer(string $value): ?string
    {
        if (preg_match('/^(-?)0*(\d+)(?:\.0+)?$/D', $value, $matches) !== 1) {
            return null;
        }

        return $matches[2] === '0' ? '0' : $matches[1] . $matches[2];
    }
}
