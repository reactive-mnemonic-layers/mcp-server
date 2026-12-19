<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Helper;

/**
 * Turns a value that came from PHP arrays into the form JSON has it in. They do not tell `{}` from
 * `[]`, nor `{"0": "a"}` from `["a"]`, so the schema is asked which of the two it expects.
 *
 * @internal
 */
final class ValuePreparer
{
    /**
     * Keywords that say something about the value they stand next to, not about a part of it.
     */
    private const array IN_PLACE_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'if', 'then', 'else', 'not'];

    /**
     * Keywords that only say something about an object.
     */
    private const array OBJECT_KEYWORDS = [
        'additionalProperties', 'dependentRequired', 'dependentSchemas', 'maxProperties', 'minProperties',
        'patternProperties', 'properties', 'propertyNames', 'required', 'unevaluatedProperties',
    ];

    /**
     * Keywords that only say something about a list.
     */
    private const array LIST_KEYWORDS = [
        'additionalItems', 'contains', 'items', 'maxItems', 'minItems', 'prefixItems', 'unevaluatedItems',
        'uniqueItems',
    ];

    /**
     * @var bool Whether the last value had a part that the schema allows to be both.
     */
    private(set) bool $isAmbiguous = false;

    /**
     * @var array<string, object[]> Every schema that applies, by the schemas they come from.
     */
    private array $applicable = [];

    /**
     * @param object $root The prepared schema.
     * @param bool $preferObject What to take a part for that the schema allows to be both.
     */
    public function __construct(private readonly object $root, private readonly bool $preferObject = false)
    {
        // ...
    }

    /**
     * @param mixed $value The value, or a part of it, with every list that may be an object
     *                     as an array.
     * @param array|null $schemas The schemas it has to match, or null for the whole value.
     *
     * @return mixed
     */
    public function prepare(mixed $value, ?array $schemas = null): mixed
    {
        if (!is_array($value) && !is_object($value)) {
            return $value;
        }

        $schemas = $this->applicableSchemas($schemas ?? [$this->root]);
        if (is_object($value) || $this->expectsObject($schemas)) {
            $object = [];
            foreach ((array) $value as $name => $child) {
                $object[$name] = is_scalar($child)
                    ? $child
                    : $this->prepare($child, $this->propertySchemas($schemas, (string) $name));
            }

            return (object) $object;
        }

        foreach ($value as $index => $child) {
            if (!is_scalar($child)) {
                $value[$index] = $this->prepare($child, $this->itemSchemas($schemas, $index));
            }
        }

        return $value;
    }

    /**
     * @param object[] $schemas Every schema that applies to a list.
     *
     * @return bool Whether it has to be an object.
     */
    private function expectsObject(array $schemas): bool
    {
        $types = [];
        $hasObjectKeyword = $hasListKeyword = false;
        foreach ($schemas as $schema) {
            array_push($types, ...(array) ($schema->type ?? []));
            $hasObjectKeyword = $hasObjectKeyword || $this->hasAnyOf($schema, self::OBJECT_KEYWORDS);
            $hasListKeyword = $hasListKeyword || $this->hasAnyOf($schema, self::LIST_KEYWORDS);
        }

        $object = in_array('object', $types, true) || ($types === [] && $hasObjectKeyword);
        $list = in_array('array', $types, true) || ($types === [] && $hasListKeyword);
        if ($object && $list) {
            $this->isAmbiguous = true;

            return $this->preferObject;
        }

        return $object;
    }

    /**
     * @param object $schema The schema.
     * @param string[] $keywords The keywords to look for.
     *
     * @return bool
     */
    private function hasAnyOf(object $schema, array $keywords): bool
    {
        return array_any($keywords, static fn (string $keyword): bool => property_exists($schema, $keyword));
    }

    /**
     * Adds the schemas that the given ones refer to or are composed of.
     *
     * @param array $schemas The schemas. Booleans are left out, as they say nothing here.
     *
     * @return object[]
     */
    private function applicableSchemas(array $schemas): array
    {
        $queue = array_values(array_filter($schemas, is_object(...)));
        $key = implode(',', array_map(spl_object_id(...), $queue));
        if (isset($this->applicable[$key])) {
            return $this->applicable[$key];
        }

        $found = [];
        while (($schema = array_shift($queue)) !== null) {
            if (!is_object($schema) || isset($found[spl_object_id($schema)])) {
                continue;
            }
            $found[spl_object_id($schema)] = $schema;
            if (is_string($schema->{'$ref'} ?? null)) {
                $queue[] = $this->referenced($schema->{'$ref'});
            }
            foreach (self::IN_PLACE_KEYWORDS as $keyword) {
                $value = $schema->{$keyword} ?? null;
                array_push($queue, ...(is_array($value) ? $value : [$value ?? true]));
            }
            foreach ((array) ($schema->dependentSchemas ?? []) as $dependent) {
                $queue[] = $dependent;
            }
        }

        return $this->applicable[$key] = array_values($found);
    }

    /**
     * @param object[] $schemas Every schema that applies to an object.
     * @param string $name The name of one of its properties.
     *
     * @return array The schemas for the property.
     */
    private function propertySchemas(array $schemas, string $name): array
    {
        $found = [];
        foreach ($schemas as $schema) {
            $isKnown = false;
            $properties = $schema->properties ?? null;
            if (is_object($properties) && property_exists($properties, $name)) {
                $found[] = $properties->{$name};
                $isKnown = true;
            }
            foreach ((array) ($schema->patternProperties ?? []) as $pattern => $propertySchema) {
                if (@preg_match(Helper::patternToRegex((string) $pattern), $name) === 1) {
                    $found[] = $propertySchema;
                    $isKnown = true;
                }
            }
            if (!$isKnown) {
                $found[] = $schema->additionalProperties ?? true;
                $found[] = $schema->unevaluatedProperties ?? true;
            }
        }

        return $found;
    }

    /**
     * @param object[] $schemas Every schema that applies to a list.
     * @param int $index The index of one of its items.
     *
     * @return array The schemas for the item.
     */
    private function itemSchemas(array $schemas, int $index): array
    {
        $found = [];
        foreach ($schemas as $schema) {
            $items = $schema->items ?? true;
            $prefix = is_array($items) ? $items : $schema->prefixItems ?? [];
            $rest = is_array($items) ? $schema->additionalItems ?? true : $items;
            $found[] = $prefix[$index] ?? $rest;
            $found[] = $schema->contains ?? true;
            $found[] = $schema->unevaluatedItems ?? true;
        }

        return $found;
    }

    /**
     * Finds the target of a reference inside the schema. Only the plain `#` and `#/…` forms
     * are followed: what another form leads to has no say in what a value is taken for.
     *
     * @param string $reference The value of "$ref".
     *
     * @return mixed The schema, or null if it was not found.
     */
    private function referenced(string $reference): mixed
    {
        if ($reference === '#') {
            return $this->root;
        }
        if (!str_starts_with($reference, '#/')) {
            return null;
        }

        $target = $this->root;
        foreach (explode('/', rawurldecode(substr($reference, 2))) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            $target = is_array($target) ? $target[$segment] ?? null : $target->{$segment} ?? null;
            if (!is_array($target) && !is_object($target)) {
                return null;
            }
        }

        return $target;
    }
}
