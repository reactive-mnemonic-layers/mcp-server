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
     * @param string $keyword "uniqueItems".
     * @param ValidationLimits $limits The limits of the current validation.
     */
    public function __construct(string $keyword, private readonly ValidationLimits $limits)
    {
        parent::__construct($keyword);
    }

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
        $this->limits->spend(count($context->currentData()) >> 3);
        $seen = [];
        foreach ($context->currentData() as $item) {
            $key = JsonValue::key($item);
            $this->limits->spend(strlen($key) >> 5);
            if (isset($seen[$key])) {
                return $this->error($schema, $context, 'uniqueItems', 'Array must have unique items');
            }
            $seen[$key] = true;
        }

        return null;
    }
}
