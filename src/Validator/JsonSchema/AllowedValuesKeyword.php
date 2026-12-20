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
     * @var array<string, true> The keys of the allowed values.
     */
    private array $allowed = [];

    /**
     * @var array[] The allowed objects and lists, in their canonical form.
     */
    private array $allowedArrays = [];

    /**
     * @param string $keyword "enum" or "const".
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

        $keyword = new self($this->keyword, $this->limits);
        $keyword->allowed = array_fill_keys($values, true);
        $keyword->allowedArrays = array_values(array_filter(array_map(JsonValue::fromKey(...), $values), is_array(...)));

        return $keyword;
    }

    /**
     * @inheritDoc
     */
    public function validate(ValidationContext $context, Schema $schema): ?ValidationError
    {
        $value = $context->currentData();

        if (is_array($value) || is_object($value)) {
            $this->limits->spend(count($this->allowedArrays));
            $isAllowed = array_any(
                $this->allowedArrays,
                static fn (array $allowed): bool => JsonValue::equalsCanonical($allowed, $value)
            );
        } else {
            $isAllowed = isset($this->allowed[JsonValue::key($value)]);
        }

        return $isAllowed
            ? null
            : $this->error($schema, $context, $this->keyword, 'The value is not allowed');
    }
}
