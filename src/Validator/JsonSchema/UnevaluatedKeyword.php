<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Keyword;
use Opis\JsonSchema\Keywords\ErrorTrait;
use Opis\JsonSchema\Parsers\KeywordParser;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;

/**
 * Checks "unevaluatedProperties" and "unevaluatedItems". The library also counts the
 * properties and items of nested values as evaluated, and so lets others through.
 *
 * @internal
 */
final class UnevaluatedKeyword extends KeywordParser implements Keyword
{
    use ErrorTrait;

    /**
     * @param string $keyword "unevaluatedProperties" or "unevaluatedItems".
     * @param ValidationLimits $limits The limits of the current validation.
     */
    public function __construct(string $keyword, private readonly ValidationLimits $limits)
    {
        parent::__construct($keyword);
    }

    /**
     * @inheritDoc
     */
    public function type(): string
    {
        return $this->keyword === 'unevaluatedItems' ? self::TYPE_ARRAY : self::TYPE_OBJECT;
    }

    /**
     * @inheritDoc
     */
    public function parse(SchemaInfo $info, SchemaParser $parser, object $shared): ?Keyword
    {
        return $this->keywordExists($info->data()) ? $this : null;
    }

    /**
     * @inheritDoc
     */
    public function validate(ValidationContext $context, Schema $schema): ?ValidationError
    {
        $value = $schema->info()->data()->{$this->keyword};
        if ($value === true) {
            return null;
        }

        $rest = array_keys(array_diff_key($this->members($context), $this->evaluated($context, $schema, true)));
        if ($rest !== [] && $value === false) {
            return $this->error($schema, $context, $this->keyword, 'Not allowed', ['properties' => $rest]);
        }

        $restSchema = Subschemas::load($context->loader(), $value);
        foreach ($rest as $name) {
            if ($error = $this->validateMember($context, $restSchema, $name)) {
                return $this->error($schema, $context, $this->keyword, 'Must match', [], $error);
            }
        }

        return null;
    }

    /**
     * @param ValidationContext $context The current object or list.
     * @param Schema|null $schema The schema that applies to it.
     * @param bool $isOuter Whether this is the schema whose keyword is checked.
     *
     * @return array<int|string, mixed> The names of the properties, or the indexes of the items,
     *                                  that the schema says something about, as keys.
     */
    private function evaluated(ValidationContext $context, ?Schema $schema, bool $isOuter = false): array
    {
        $data = $schema?->info()->data();
        if (!is_object($data)) {
            return [];
        }
        if (!$isOuter && property_exists($data, $this->keyword)) {
            return $this->members($context);
        }

        // A schema can refer to itself without end.
        $this->limits->enter();
        $loader = $context->loader();
        $found = $this->keyword === 'unevaluatedItems'
            ? $this->evaluatedItems($context, $data)
            : $this->evaluatedProperties($context, $data);

        $found += $this->evaluated($context, Subschemas::referenced($loader, $schema));
        foreach ($data->allOf ?? [] as $part) {
            $found += $this->evaluated($context, Subschemas::load($loader, $part));
        }
        foreach ([...$data->anyOf ?? [], ...$data->oneOf ?? []] as $part) {
            $part = Subschemas::load($loader, $part);
            if ($part?->validate($context) === null) {
                $found += $this->evaluated($context, $part);
            }
        }
        if (property_exists($data, 'if')) {
            $condition = Subschemas::load($loader, $data->if);
            $holds = $condition === null ? $data->if : $condition->validate($context) === null;
            $found += $holds ? $this->evaluated($context, $condition) : [];
            $branch = $holds ? $data->then ?? null : $data->else ?? null;
            $found += $this->evaluated($context, Subschemas::load($loader, $branch));
        }
        if ($this->keyword === 'unevaluatedProperties') {
            foreach (array_intersect_key((array) ($data->dependentSchemas ?? []), $this->members($context)) as $part) {
                $found += $this->evaluated($context, Subschemas::load($loader, $part));
            }
        }
        $this->limits->leave();

        return $found;
    }

    /**
     * @param ValidationContext $context The current object.
     * @param object $data The decoded schema.
     *
     * @return array<int|string, mixed> The properties its own keywords say something about.
     */
    private function evaluatedProperties(ValidationContext $context, object $data): array
    {
        $members = $this->members($context);
        if (property_exists($data, 'additionalProperties')) {
            return $members;
        }

        $found = array_intersect_key($members, (array) ($data->properties ?? []));
        foreach (array_keys((array) ($data->patternProperties ?? [])) as $pattern) {
            $regex = Helper::patternToRegex((string) $pattern);
            $found += array_filter(
                $members,
                static fn (int|string $name): bool => @preg_match($regex, (string) $name) === 1,
                ARRAY_FILTER_USE_KEY
            );
        }

        return $found;
    }

    /**
     * @param ValidationContext $context The current list.
     * @param object $data The decoded schema.
     *
     * @return array<int, mixed> The items its own keywords say something about.
     */
    private function evaluatedItems(ValidationContext $context, object $data): array
    {
        $members = $this->members($context);
        if (property_exists($data, 'items')) {
            return $members;
        }

        $found = array_intersect_key($members, (array) ($data->prefixItems ?? []));
        if (property_exists($data, 'contains')) {
            $contains = Subschemas::load($context->loader(), $data->contains);
            foreach (array_keys($members) as $index) {
                $matches = $contains === null
                    ? $data->contains
                    : $this->validateMember($context, $contains, $index) === null;
                if ($matches) {
                    $found[$index] = true;
                }
            }
        }

        return $found;
    }

    /**
     * @param ValidationContext $context The current object or list.
     *
     * @return array<int|string, mixed> Its properties or items.
     */
    private function members(ValidationContext $context): array
    {
        return (array) $context->currentData();
    }

    /**
     * @param ValidationContext $context The current object or list.
     * @param Schema|null $schema The schema for the member.
     * @param int|string $name The name or index of the member.
     *
     * @return ValidationError|null
     */
    private function validateMember(ValidationContext $context, ?Schema $schema, int|string $name): ?ValidationError
    {
        $context->pushDataPath($name);
        $error = $schema?->validate($context);
        $context->popDataPath();

        return $error;
    }
}
