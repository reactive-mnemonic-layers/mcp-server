<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;

/**
 * Finds out whether an array is a JSON list or object. PHP does not tell `{}` from `[]`, nor
 * `{"0": "a"}` from `["a"]`, so the schema is asked which of the two it expects, separately
 * for each place in the value. If that leaves both open, one of them has to satisfy it.
 *
 * @internal
 */
final class ArrayForm
{
    /**
     * Keywords whose schemas apply to the same value as the keyword. Without "not", which says
     * what the value must not be, and "if" with its branches, which says what it might be.
     */
    private const array IN_PLACE_KEYWORDS = ['allOf', 'anyOf', 'oneOf'];

    /**
     * Keywords that only say something about an object.
     */
    private const array OBJECT_KEYWORDS = [
        'additionalProperties', 'dependencies', 'dependentRequired', 'dependentSchemas', 'maxProperties',
        'minProperties', 'patternProperties', 'properties', 'propertyNames', 'required', 'unevaluatedProperties',
    ];

    /**
     * Keywords that only say something about a list.
     */
    private const array LIST_KEYWORDS = [
        'additionalItems', 'contains', 'items', 'maxItems', 'minItems', 'prefixItems', 'unevaluatedItems',
        'uniqueItems',
    ];

    /**
     * @var int How deep in the value the innermost array is whose form was chosen, or -1.
     */
    private int $chosenDepth = -1;

    /**
     * @var array<int, array{bool, bool, bool, bool}> What each schema expects, by its object id.
     */
    private array $expected = [];

    /**
     * Validates an array in the form that the schema expects. Schemas that are applied to the
     * same array from within the given one get to see the same form.
     *
     * @param Schema $schema The schema.
     * @param ValidationContext $context The context, whose current value is an array.
     *
     * @return ValidationError|null
     */
    public function validate(Schema $schema, ValidationContext $context): ?ValidationError
    {
        if ($this->isChosen($context)) {
            return $schema->validate($context);
        }

        $outerDepth = $this->chosenDepth;
        $this->chosenDepth = count($context->fullDataPath());
        $value = $context->currentData();
        [$object, $list, $branchObject, $conditionObject] = $this->expects($schema, $context);
        // An empty array says nothing itself, so that even a branch that may not apply counts.
        $object = $object || ($branchObject && !$list && $value === []);

        $error = null;
        if ($list || !$object) {
            $error = $schema->validate($context);
        }
        $isOnlyList = $list && !$object;
        $isOnlyObject = $object && !$list;
        // A list with items is only tried as an object where the schema speaks of one.
        $isOpen = !$isOnlyList && ($object || $branchObject || $conditionObject || $value === []);
        if ($isOnlyObject || ($error !== null && $isOpen)) {
            $context->setCurrentData((object) $value);
            $objectError = $schema->validate($context);
            $context->setCurrentData($value);
            $error = $objectError === null ? null : $error ?? $objectError;
        }
        $this->chosenDepth = $outerDepth;

        return $error;
    }

    /**
     * @param ValidationContext $context The context.
     *
     * @return bool Whether the form of the current array is settled.
     */
    public function isChosen(ValidationContext $context): bool
    {
        return count($context->fullDataPath()) === $this->chosenDepth;
    }

    /**
     * @param Schema $schema The schema.
     * @param ValidationContext $context The context.
     *
     * @return array{bool, bool, bool, bool} Whether the schema mentions an object, a list, an
     *                                       object in "then" or "else", and one in "if" or "not".
     */
    private function expects(Schema $schema, ValidationContext $context): array
    {
        $id = spl_object_id($schema->info()->data());
        if (isset($this->expected[$id])) {
            return $this->expected[$id];
        }

        // Also ends the search in a schema that contains itself.
        $this->expected[$id] = [false, false, false, false];
        $object = $list = $branchObject = $conditionObject = false;
        $queue = [$schema];
        $seen = [];
        while (($next = array_shift($queue)) !== null) {
            $data = $next->info()->data();
            if (!is_object($data) || isset($seen[spl_object_id($data)])) {
                continue;
            }
            $seen[spl_object_id($data)] = true;

            $types = (array) ($data->type ?? []);
            $object = $object || ($types === [] ? $this->hasAnyOf($data, self::OBJECT_KEYWORDS) : in_array('object', $types, true));
            $list = $list || ($types === [] ? $this->hasAnyOf($data, self::LIST_KEYWORDS) : in_array('array', $types, true));

            foreach (['then', 'else', 'if', 'not'] as $keyword) {
                $part = Subschemas::load($context->loader(), $data->{$keyword} ?? null);
                $mentionsObject = $part !== null && $this->expects($part, $context)[0];
                if ($keyword === 'then' || $keyword === 'else') {
                    $branchObject = $branchObject || $mentionsObject;
                } else {
                    $conditionObject = $conditionObject || $mentionsObject;
                }
            }

            $queue[] = Subschemas::referenced($context->loader(), $next);
            foreach (self::IN_PLACE_KEYWORDS as $keyword) {
                $value = $data->{$keyword} ?? null;
                foreach ($value ?? [] as $part) {
                    $queue[] = Subschemas::load($context->loader(), $part);
                }
            }
            $queue = array_filter($queue);
        }

        return $this->expected[$id] = [$object, $list, $branchObject, $conditionObject];
    }

    /**
     * @param object $schema The decoded schema.
     * @param string[] $keywords The keywords to look for.
     *
     * @return bool
     */
    private function hasAnyOf(object $schema, array $keywords): bool
    {
        return array_any($keywords, static fn (string $keyword): bool => property_exists($schema, $keyword));
    }
}
