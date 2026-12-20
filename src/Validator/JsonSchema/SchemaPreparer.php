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
        'additionalItems', 'additionalProperties', 'contains', 'else', 'if', 'items', 'not',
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
     * Keywords in which an empty array is a list or a plain value, also below unknown keywords.
     */
    private const array VALUE_KEYWORDS = [
        'const', 'default', 'dependencies', 'dependentRequired', 'enum', 'examples', 'required',
    ];

    /**
     * Keywords with a list or a plain value, in which an empty array is not a schema.
     */
    private const array KNOWN_LISTS = [
        ...self::SCHEMA_KEYWORDS, ...self::SCHEMA_LIST_KEYWORDS, ...self::SCHEMA_MAP_KEYWORDS,
        'const', 'default', 'enum', 'examples', 'required', 'type',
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
     * @var list<object> Every schema that was prepared.
     */
    private(set) array $subschemas = [];

    /**
     * @var array<int, true> Their object ids, as keys.
     */
    private array $prepared = [];

    /**
     * @var string The dialect of the whole schema.
     */
    private string $dialect = '2020-12';

    /**
     * @var string[] References that stand for the whole schema, besides "#".
     */
    private array $rootReferences = [];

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

        if (is_object($schema)) {
            $this->dialect = $this->dialect($schema) ?? $this->dialect;
            $this->prepareId($schema);
        }

        return [$this->prepareSchema($schema), $this->dialect];
    }

    /**
     * Gives the whole schema an "$id" that the library can work with: an absolute URI without
     * a fragment. Draft-07 allows one, which names an anchor.
     *
     * @param object $root The whole schema.
     *
     * @return void
     */
    private function prepareId(object $root): void
    {
        $id = $root->{'$id'} ?? null;
        if (!is_string($id)) {
            return;
        }

        $fragment = strstr($id, '#');
        if ($this->dialect === '07' && $fragment !== false && $fragment !== '#') {
            $this->rootReferences = [$id, $fragment];
            $id = strstr($id, '#', true);
        }
        if ($id === '') {
            unset($root->{'$id'});
        } elseif (preg_match('/^[a-z][a-z0-9+.-]*:/i', $id) !== 1) {
            $root->{'$id'} = 'json-schema:///' . ltrim($id, '/');
        } else {
            $root->{'$id'} = $id;
        }
    }

    /**
     * Prepares a schema and the schemas in it. One that was prepared before is left alone.
     *
     * @param mixed $schema The decoded (sub)schema.
     * @param int $depth How many schemas this one is nested in.
     *
     * @return object|bool
     *
     * @throws InvalidSchemaException If the schema is malformed or not supported.
     */
    public function prepareSchema(mixed $schema, int $depth = 0): object|bool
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

        if (isset($this->prepared[spl_object_id($schema)])) {
            return $schema;
        }
        if (($this->dialect($schema) ?? $this->dialect) !== $this->dialect) {
            throw new InvalidSchemaException('The schema mixes JSON Schema dialects, which is not supported');
        }
        unset($schema->{'$schema'});
        $this->register($schema);
        if (!is_string($schema->{'$id'} ?? '')) {
            throw new InvalidSchemaException('The "$id" of a schema must be a string');
        }
        if (in_array($schema->{'$ref'} ?? null, $this->rootReferences, true)) {
            $schema->{'$ref'} = '#';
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
            // Kept otherwise, as a "$ref" may lead there.
            if (preg_match('/"\$(id|anchor)"/', (string) json_encode($schema->{$keyword} ?? null)) === 1) {
                unset($schema->{$keyword});
            }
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
                || ($keyword === 'items' && $this->dialect === '07' && is_array($value) && $value !== [])
            ) {
                if (!is_array($value)) {
                    throw new InvalidSchemaException(sprintf('"%s" must be a list of schemas', $keyword));
                }
                $schema->{$keyword} = array_map(
                    fn (mixed $item): object|bool => $this->prepareSchema($item, $depth + 1),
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
                $schema->{$keyword} = $this->prepareSchema($value, $depth + 1);
            } elseif (in_array($keyword, self::SCHEMA_MAP_KEYWORDS, true)) {
                $schema->{$keyword} = $this->prepareMap($keyword, $value, $depth);
            }
        }
        // Other keywords are left alone. If a "$ref" leads into one, the schema there is prepared
        // when it is first used. Only an empty one would not be found by then.
        foreach (get_object_vars($schema) as $keyword => $value) {
            if (!in_array((string) $keyword, self::KNOWN_LISTS, true)) {
                $schema->{$keyword} = $this->withEmptySchemas($value);
            }
        }

        return $schema;
    }

    /**
     * @param mixed $value The value of a keyword that is not known, or a part of it.
     *
     * @return mixed The value with `{}` in place of each `[]` that could be an empty schema.
     */
    private function withEmptySchemas(mixed $value): mixed
    {
        if ($value === []) {
            return (object) [];
        }
        if (is_array($value)) {
            return array_map($this->withEmptySchemas(...), $value);
        }
        if (is_object($value)) {
            foreach (get_object_vars($value) as $name => $part) {
                if (!in_array((string) $name, self::VALUE_KEYWORDS, true)) {
                    $value->{$name} = $this->withEmptySchemas($part);
                }
            }
        }

        return $value;
    }

    /**
     * @param object $schema A prepared schema.
     *
     * @return object The same schema.
     */
    private function register(object $schema): object
    {
        $this->prepared[spl_object_id($schema)] = true;

        return $this->subschemas[] = $schema;
    }

    /**
     * @param string $keyword The keyword the map belongs to.
     * @param mixed $map Its decoded value.
     * @param int $depth How many schemas the keyword is nested in.
     *
     * @return object
     *
     * @throws InvalidSchemaException If the map is malformed or not supported.
     */
    private function prepareMap(string $keyword, mixed $map, int $depth): object
    {
        if (!is_array($map) && !is_object($map)) {
            throw new InvalidSchemaException(sprintf('"%s" must be an object', $keyword));
        }

        $prepared = [];
        // Also a list: PHP turns the property names "0", "1" and so on into one.
        foreach ((array) $map as $name => $value) {
            $isNames = $keyword === 'dependentRequired'
                || ($keyword === 'dependencies' && is_array($value) && $value !== []);
            $prepared[$name] = $isNames ? $value : $this->prepareSchema($value, $depth + 1);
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
