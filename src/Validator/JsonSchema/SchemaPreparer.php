<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Alcedo\Rml\McpServer\Exception\InvalidSchemaException;
use JsonException;

/**
 * Turns a schema written as PHP arrays into the objects the JSON Schema library works on,
 * and rejects what the library cannot validate correctly.
 *
 * @internal
 */
final class SchemaPreparer
{
    /**
     * The supported dialects, as the library names them.
     */
    private const array DIALECTS = [
        'json-schema.org/draft/2020-12/schema' => '2020-12',
        'json-schema.org/draft-07/schema' => '07',
    ];

    /**
     * Keywords whose value is a schema.
     */
    public const array SCHEMA_KEYWORDS = [
        'additionalItems', 'additionalProperties', 'contains', 'contentSchema', 'else', 'if', 'items', 'not',
        'propertyNames', 'then', 'unevaluatedItems', 'unevaluatedProperties',
    ];

    /**
     * Keywords whose value is a list of schemas.
     */
    public const array SCHEMA_LIST_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /**
     * Keywords whose value is a map with a schema, or in some of them a list of names, for
     * each key.
     */
    public const array SCHEMA_MAP_KEYWORDS = [
        '$defs', 'definitions', 'dependencies', 'dependentRequired', 'dependentSchemas', 'patternProperties',
        'properties',
    ];

    /**
     * The library finds the wrong target for these, so that invalid values would pass.
     */
    private const array UNSUPPORTED_KEYWORDS = ['$dynamicRef', '$recursiveRef'];

    /**
     * The deepest nesting of subschemas.
     */
    private const int MAX_DEPTH = 128;

    /**
     * @param array $schema The schema as declared by a tool.
     *
     * @return array{object, string} The prepared schema, and the dialect it is written in.
     *
     * @throws InvalidSchemaException If the schema is malformed or not supported.
     */
    public function prepare(array $schema): array
    {
        try {
            $schema = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidSchemaException('The schema cannot be encoded as JSON', previous: $exception);
        }

        $dialect = is_object($schema) ? $this->dialect($schema) ?? '2020-12' : '2020-12';
        $schema = $this->prepareSchema($schema, $dialect, 0);
        if (is_string($schema->{'$id'} ?? null) && preg_match('/^[a-z][a-z0-9+.-]*:/i', $schema->{'$id'}) !== 1) {
            // The library needs an absolute URI to resolve "$ref" against.
            $schema->{'$id'} = 'json-schema:///' . ltrim($schema->{'$id'}, '/');
        }

        return [$schema, $dialect];
    }

    /**
     * @param mixed $schema The decoded (sub)schema.
     * @param string $dialect The dialect of the whole schema.
     * @param int $depth How many schemas this one is nested in.
     *
     * @return object|bool
     *
     * @throws InvalidSchemaException If the schema is malformed or not supported.
     */
    private function prepareSchema(mixed $schema, string $dialect, int $depth): object|bool
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidSchemaException(sprintf('The schema is nested deeper than %d levels', self::MAX_DEPTH));
        }
        if (is_bool($schema)) {
            return $schema;
        }
        // PHP has one empty array for both {} and [], and a schema is never a list.
        if ($schema === []) {
            return (object) [];
        }
        if (!is_object($schema)) {
            throw new InvalidSchemaException('The schema has a value that is not a schema where one is required');
        }

        if (($this->dialect($schema) ?? $dialect) !== $dialect) {
            throw new InvalidSchemaException('The schema mixes JSON Schema dialects, which is not supported');
        }
        unset($schema->{'$schema'});
        if (!is_string($schema->{'$id'} ?? '')) {
            throw new InvalidSchemaException('The "$id" of a schema must be a string');
        }
        foreach (self::UNSUPPORTED_KEYWORDS as $keyword) {
            if (property_exists($schema, $keyword)) {
                throw new InvalidSchemaException(sprintf('The JSON Schema keyword "%s" is not supported', $keyword));
            }
        }

        foreach (get_object_vars($schema) as $keyword => $value) {
            $keyword = (string) $keyword;
            if (in_array($keyword, self::SCHEMA_LIST_KEYWORDS, true)
                // The older form of "prefixItems".
                || ($keyword === 'items' && $dialect === '07' && is_array($value) && $value !== [])
            ) {
                if (!is_array($value)) {
                    throw new InvalidSchemaException(sprintf('"%s" must be a list of schemas', $keyword));
                }
                $schema->{$keyword} = array_map(
                    fn (mixed $item): object|bool => $this->prepareSchema($item, $dialect, $depth + 1),
                    $value
                );
            } elseif (in_array($keyword, self::SCHEMA_KEYWORDS, true)) {
                $schema->{$keyword} = $this->prepareSchema($value, $dialect, $depth + 1);
            } elseif (in_array($keyword, self::SCHEMA_MAP_KEYWORDS, true)) {
                $schema->{$keyword} = $this->prepareMap($keyword, $value, $dialect, $depth);
            }
        }

        return $schema;
    }

    /**
     * @param string $keyword The keyword the map belongs to.
     * @param mixed $map Its decoded value.
     * @param string $dialect The dialect of the whole schema.
     * @param int $depth How many schemas the keyword is nested in.
     *
     * @return object
     *
     * @throws InvalidSchemaException If the map is malformed or not supported.
     */
    private function prepareMap(string $keyword, mixed $map, string $dialect, int $depth): object
    {
        if (!is_array($map) && !is_object($map)) {
            throw new InvalidSchemaException(sprintf('"%s" must be an object', $keyword));
        }

        $prepared = [];
        // Also a list: PHP turns the property names "0", "1" and so on into one.
        foreach ((array) $map as $name => $value) {
            $isNames = $keyword === 'dependentRequired'
                || ($keyword === 'dependencies' && is_array($value) && $value !== []);
            $prepared[$name] = $isNames ? $value : $this->prepareSchema($value, $dialect, $depth + 1);
        }

        return (object) $prepared;
    }

    /**
     * @param object $schema The (sub)schema.
     *
     * @return string|null The dialect it declares, or null if it declares none.
     *
     * @throws InvalidSchemaException If the dialect is not supported.
     */
    private function dialect(object $schema): ?string
    {
        if (!property_exists($schema, '$schema')) {
            return null;
        }

        $uri = $schema->{'$schema'};
        $dialect = is_string($uri)
            ? self::DIALECTS[preg_replace('~^https?://|#$~D', '', $uri)] ?? null
            : null;

        return $dialect ?? throw new InvalidSchemaException(sprintf(
            'Unsupported JSON Schema dialect %s. Supported: 2020-12 and draft-07',
            json_encode($uri, JSON_UNESCAPED_SLASHES)
        ));
    }
}
