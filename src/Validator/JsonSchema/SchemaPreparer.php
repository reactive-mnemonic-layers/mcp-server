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
    private const array SCHEMA_KEYWORDS = [
        'additionalItems', 'additionalProperties', 'contains', 'contentSchema', 'else', 'if', 'items', 'not',
        'propertyNames', 'then', 'unevaluatedItems', 'unevaluatedProperties',
    ];

    /**
     * Keywords whose value is a list of schemas.
     */
    private const array SCHEMA_LIST_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /**
     * Keywords whose value is a map with a schema, or in some of them a list of names, for
     * each key.
     */
    private const array SCHEMA_MAP_KEYWORDS = [
        '$defs', 'definitions', 'dependencies', 'dependentRequired', 'dependentSchemas', 'patternProperties',
        'properties',
    ];

    /**
     * The library finds the wrong target for these, so that invalid values would pass.
     */
    private const array UNSUPPORTED_KEYWORDS = ['$dynamicRef', '$recursiveRef'];

    /**
     * Keywords with plain values that have no say in the validation. The library would look
     * for an "$id" in them.
     */
    private const array ANNOTATIONS = ['default', 'examples'];

    /**
     * The deepest nesting of subschemas.
     */
    private const int MAX_DEPTH = 128;

    /**
     * @var array<int, object> Every schema that was prepared, by its object id.
     */
    private(set) array $subschemas = [];

    /**
     * @var list<array{string, object}> Every "$ref", with the schema that its "#" stands for.
     */
    private array $references = [];

    /**
     * @var array<string, object> The schemas that have an "$id", by it.
     */
    private array $resources = [];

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
        $this->prepareTargets($dialect);
        if ($dialect === '07') {
            $this->removeFragment($schema);
        }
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
     * @param object|null $resource The innermost schema around this one that has an "$id", or
     *                              the whole schema.
     *
     * @return object|bool
     *
     * @throws InvalidSchemaException If the schema is malformed or not supported.
     */
    private function prepareSchema(mixed $schema, string $dialect, int $depth, ?object $resource = null): object|bool
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidSchemaException(sprintf('The schema is nested deeper than %d levels', self::MAX_DEPTH));
        }
        if (is_bool($schema)) {
            return $schema;
        }
        // PHP has one empty array for both {} and [], and a schema is never a list.
        if ($schema === []) {
            return $this->register((object) []);
        }
        if (!is_object($schema)) {
            throw new InvalidSchemaException('The schema has a value that is not a schema where one is required');
        }

        if (isset($this->subschemas[spl_object_id($schema)])) {
            return $schema;
        }
        if (($this->dialect($schema) ?? $dialect) !== $dialect) {
            throw new InvalidSchemaException('The schema mixes JSON Schema dialects, which is not supported');
        }
        unset($schema->{'$schema'});
        $this->register($schema);
        if (!is_string($schema->{'$id'} ?? '')) {
            throw new InvalidSchemaException('The "$id" of a schema must be a string');
        }
        $resource ??= $schema;
        // In draft-07, one that starts with "#" is an anchor.
        if (($schema->{'$id'} ?? '') !== '' && $schema->{'$id'}[0] !== '#') {
            $resource = $schema;
            $this->resources[rtrim($schema->{'$id'}, '#')] = $schema;
        }
        if (is_string($schema->{'$ref'} ?? null)) {
            $this->references[] = [$schema->{'$ref'}, $resource];
        }
        foreach (self::UNSUPPORTED_KEYWORDS as $keyword) {
            if (property_exists($schema, $keyword)) {
                throw new InvalidSchemaException(sprintf('The JSON Schema keyword "%s" is not supported', $keyword));
            }
        }

        foreach ((array) ($schema->type ?? []) as $type) {
            if (!is_string($type)) {
                throw new InvalidSchemaException('"type" must be a string or a list of strings');
            }
        }
        foreach (self::ANNOTATIONS as $keyword) {
            unset($schema->{$keyword});
        }
        // Replaced by their keys, so that the library does not look for an "$id" in them either.
        if (property_exists($schema, 'const')) {
            $schema->const = JsonValue::key($schema->const);
        }
        if (is_array($schema->enum ?? null)) {
            $schema->enum = array_map(JsonValue::key(...), $schema->enum);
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
                    fn (mixed $item): object|bool => $this->prepareSchema($item, $dialect, $depth + 1, $resource),
                    $value
                );
                if ($keyword === 'allOf' || $keyword === 'oneOf') {
                    // The library refuses some combinations of booleans and empty schemas in these.
                    $schema->{$keyword} = array_map(
                        fn (object|bool $item): object => match (true) {
                            $item === false => $this->register((object) ['not' => true]),
                            $item === true, get_object_vars($item) === [] => $this->register((object) ['not' => false]),
                            default => $item,
                        },
                        $schema->{$keyword}
                    );
                }
            } elseif (in_array($keyword, self::SCHEMA_KEYWORDS, true)) {
                $schema->{$keyword} = $this->prepareSchema($value, $dialect, $depth + 1, $resource);
            } elseif (in_array($keyword, self::SCHEMA_MAP_KEYWORDS, true)) {
                $schema->{$keyword} = $this->prepareMap($keyword, $value, $dialect, $depth, $resource);
            }
            // Other keywords are left alone, until a "$ref" turns out to lead into them.
        }

        return $schema;
    }

    /**
     * @param object $schema A prepared schema.
     *
     * @return object The same schema.
     */
    private function register(object $schema): object
    {
        return $this->subschemas[spl_object_id($schema)] = $schema;
    }

    /**
     * Prepares the schemas that a "$ref" finds under a key that is not a keyword.
     *
     * @param string $dialect The dialect of the whole schema.
     *
     * @return void
     *
     * @throws InvalidSchemaException If such a schema is malformed or not supported.
     */
    private function prepareTargets(string $dialect): void
    {
        // Grows while it is walked: a target can have references of its own.
        for ($i = 0; $i < count($this->references); $i++) {
            [$reference, $resource] = $this->references[$i];
            [$uri, $pointer] = explode('#/', $reference, 2) + [1 => null];
            $start = $uri === '' ? $resource : $this->resources[$uri] ?? null;
            if ($pointer === null || $start === null) {
                continue;
            }

            $target = &$start;
            foreach (explode('/', $pointer) as $segment) {
                $segment = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($segment));
                if (is_object($target) && property_exists($target, $segment)) {
                    $target = &$target->{$segment};
                } elseif (is_array($target) && isset($target[$segment])) {
                    $target = &$target[$segment];
                } else {
                    // Leads nowhere, which the library reports.
                    unset($target, $start);
                    continue 2;
                }
            }
            $target = $this->prepareSchema($target, $dialect, 0, $resource);
            unset($target, $start);
        }
    }

    /**
     * Draft-07 allows the "$id" of the whole schema to name an anchor, which the library does not.
     *
     * @param object|bool $root The whole schema.
     *
     * @return void
     */
    private function removeFragment(object|bool $root): void
    {
        $id = $root->{'$id'} ?? '';
        $fragment = strstr($id, '#');
        if ($fragment === false || $fragment === '#') {
            return;
        }

        $root->{'$id'} = strstr($id, '#', true);
        if ($root->{'$id'} === '') {
            unset($root->{'$id'});
        }
        foreach ($this->subschemas as $schema) {
            if (in_array($schema->{'$ref'} ?? null, [$id, $fragment], true)) {
                $schema->{'$ref'} = '#';
            }
        }
    }

    /**
     * @param string $keyword The keyword the map belongs to.
     * @param mixed $map Its decoded value.
     * @param string $dialect The dialect of the whole schema.
     * @param int $depth How many schemas the keyword is nested in.
     * @param object $resource The innermost schema around it that has an "$id", or the whole one.
     *
     * @return object
     *
     * @throws InvalidSchemaException If the map is malformed or not supported.
     */
    private function prepareMap(
        string $keyword,
        mixed $map,
        string $dialect,
        int $depth,
        object $resource
    ): object {
        if (!is_array($map) && !is_object($map)) {
            throw new InvalidSchemaException(sprintf('"%s" must be an object', $keyword));
        }

        $prepared = [];
        // Also a list: PHP turns the property names "0", "1" and so on into one.
        foreach ((array) $map as $name => $value) {
            $isNames = $keyword === 'dependentRequired'
                || ($keyword === 'dependencies' && is_array($value) && $value !== []);
            $prepared[$name] = $isNames ? $value : $this->prepareSchema($value, $dialect, $depth + 1, $resource);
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
