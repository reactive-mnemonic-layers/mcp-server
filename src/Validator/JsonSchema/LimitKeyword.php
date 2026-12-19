<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Keyword;
use Opis\JsonSchema\Keywords\ErrorTrait;
use Opis\JsonSchema\Parsers\KeywordParser;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;

/**
 * Checks "minimum", "maximum", "exclusiveMinimum" and "exclusiveMaximum". The library turns
 * the limit into a float, for which 9007199254740993 equals 9007199254740992.
 *
 * @internal
 */
final class LimitKeyword extends KeywordParser implements Keyword
{
    use ErrorTrait;

    /**
     * @var int|float The limit.
     */
    private int|float $limit = 0;

    /**
     * @inheritDoc
     */
    public function type(): string
    {
        return self::TYPE_NUMBER;
    }

    /**
     * @inheritDoc
     */
    public function parse(SchemaInfo $info, SchemaParser $parser, object $shared): ?Keyword
    {
        if (!$this->keywordExists($info->data())) {
            return null;
        }

        $limit = $this->keywordValue($info->data());
        if (!is_int($limit) && !is_float($limit)) {
            throw $this->keywordException('{keyword} must be a number', $info);
        }

        $keyword = new self($this->keyword);
        $keyword->limit = $limit;

        return $keyword;
    }

    /**
     * @inheritDoc
     */
    public function validate(ValidationContext $context, Schema $schema): ?ValidationError
    {
        $value = $context->currentData();
        $isWithin = match ($this->keyword) {
            'minimum' => $value >= $this->limit,
            'maximum' => $value <= $this->limit,
            'exclusiveMinimum' => $value > $this->limit,
            'exclusiveMaximum' => $value < $this->limit,
        };

        return $isWithin
            ? null
            : $this->error($schema, $context, $this->keyword, 'Out of range', ['limit' => $this->limit]);
    }
}
