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
 * Checks "enum" and "const". The library tells `{}` from `[]` in them, which a schema written
 * as PHP arrays cannot. Works on the keys that {@see SchemaPreparer} replaces the values by.
 *
 * @internal
 */
final class AllowedValuesKeyword extends KeywordParser implements Keyword
{
    use ErrorTrait;

    /**
     * @var string[] The keys of the allowed values.
     */
    private array $allowed = [];

    /**
     * @inheritDoc
     */
    public function type(): string
    {
        return self::TYPE_BEFORE;
    }

    /**
     * @inheritDoc
     */
    public function parse(SchemaInfo $info, SchemaParser $parser, object $shared): ?Keyword
    {
        if (!$this->keywordExists($info->data())) {
            return null;
        }

        $values = $this->keywordValue($info->data());
        if ($this->keyword === 'const') {
            $values = [$values];
        } elseif (!is_array($values)) {
            throw $this->keywordException('{keyword} must be an array', $info);
        }

        $keyword = new self($this->keyword);
        $keyword->allowed = $values;

        return $keyword;
    }

    /**
     * @inheritDoc
     */
    public function validate(ValidationContext $context, Schema $schema): ?ValidationError
    {
        $value = $context->currentData();

        return array_any($this->allowed, static fn (string $key): bool => JsonValue::matches($key, $value))
            ? null
            : $this->error($schema, $context, $this->keyword, 'The value is not allowed');
    }
}
