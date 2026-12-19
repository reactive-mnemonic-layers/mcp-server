<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Keyword;
use Opis\JsonSchema\Keywords\ErrorTrait;
use Opis\JsonSchema\Parsers\Keywords\UniqueItemsKeywordParser;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;

/**
 * Checks "uniqueItems" in linear time. The library compares every item with every other, so
 * a client could keep the server busy for minutes with one long list.
 *
 * @internal
 */
final class UniqueItemsKeyword extends UniqueItemsKeywordParser implements Keyword
{
    use ErrorTrait;

    /**
     * @inheritDoc
     */
    public function parse(SchemaInfo $info, SchemaParser $parser, object $shared): ?Keyword
    {
        // The parent rejects a value that is not a boolean.
        return parent::parse($info, $parser, $shared) === null ? null : $this;
    }

    /**
     * @inheritDoc
     */
    public function validate(ValidationContext $context, Schema $schema): ?ValidationError
    {
        $seen = [];
        foreach ($context->currentData() as $item) {
            $key = serialize($this->canonical($item));
            if (isset($seen[$key])) {
                return $this->error($schema, $context, 'uniqueItems', 'Array must have unique items');
            }
            $seen[$key] = true;
        }

        return null;
    }

    /**
     * @param mixed $value The decoded JSON value.
     *
     * @return mixed The same for values that are equal in JSON: the order of properties does
     *               not matter, and neither does the notation of a number.
     */
    private function canonical(mixed $value): mixed
    {
        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            return (int) $value;
        }
        if (is_object($value)) {
            $properties = array_map($this->canonical(...), get_object_vars($value));
            ksort($properties, SORT_STRING);

            return (object) $properties;
        }

        return is_array($value) ? array_map($this->canonical(...), $value) : $value;
    }
}
