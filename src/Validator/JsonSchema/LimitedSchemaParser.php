<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Closure;
use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Parsers\Drafts\Draft07;
use Opis\JsonSchema\Parsers\Drafts\Draft202012;
use Opis\JsonSchema\Parsers\KeywordParser;
use Opis\JsonSchema\Parsers\Keywords\ConstKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\ContentEncodingKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\ContentMediaTypeKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\ContentSchemaKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\EnumKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\ExclusiveMaximumKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\ExclusiveMinimumKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\FormatKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\MaximumKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\MinimumKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\MultipleOfKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\PatternKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\PatternPropertiesKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\UnevaluatedItemsKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\UnevaluatedPropertiesKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\UniqueItemsKeywordParser;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Parsers\Vocabulary;
use Opis\JsonSchema\Schema;

/**
 * Reads schemas the way this package needs them: each subschema counts towards the limits,
 * keywords that the library gets wrong or slow are replaced, and those that only describe a
 * value ("format" and "content…") are not enforced.
 *
 * @internal
 */
final class LimitedSchemaParser extends SchemaParser
{
    /**
     * @var ArrayForm Tells lists from objects in the current validation.
     */
    private readonly ArrayForm $arrayForm;

    /**
     * @var ResultCache The results of the current validation.
     */
    private readonly ResultCache $results;

    /**
     * @param ValidationLimits $limits The limits of the current validation.
     * @param SchemaPreparer $preparer What prepared the whole schema.
     */
    public function __construct(private readonly ValidationLimits $limits, private readonly SchemaPreparer $preparer)
    {
        $this->arrayForm = new ArrayForm();
        $this->results = new ResultCache($limits);
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    public function parseSchema(SchemaInfo $info): Schema
    {
        if ($info->isObject()) {
            // Not done yet for a schema under an unknown keyword that a "$ref" leads to.
            $this->preparer->prepareSchema($info->data());
        }

        return new LimitedSchema(parent::parseSchema($info), $this->limits, $this->arrayForm, $this->results);
    }

    /**
     * Checks the keywords of a schema, which otherwise only happens when it is applied.
     *
     * @param SchemaInfo $info The schema.
     *
     * @return void
     *
     * @throws SchemaException If one is malformed.
     */
    public function check(SchemaInfo $info): void
    {
        if ($info->isObject()) {
            $this->parseSchemaObject($info);
        }
    }

    /**
     * @inheritDoc
     */
    protected function getDrafts(?Vocabulary $extraVocabulary): array
    {
        // Without the extra vocabulary, which has the library's own additions to the standard.
        $adapt = $this->adaptKeywords(...);

        return [
            '07' => new class ($adapt) extends Draft07 {
                public function __construct(Closure $adapt)
                {
                    parent::__construct();
                    $this->keywords = $adapt($this->keywords);
                }
            },
            '2020-12' => new class ($adapt) extends Draft202012 {
                public function __construct(Closure $adapt)
                {
                    parent::__construct();
                    $this->keywords = $adapt($this->keywords);
                }
            },
        ];
    }

    /**
     * @param KeywordParser[] $parsers The keywords of a dialect.
     *
     * @return KeywordParser[] The keywords as this package handles them.
     */
    private function adaptKeywords(array $parsers): array
    {
        $adapted = [];
        foreach ($parsers as $parser) {
            $adapted[] = match (true) {
                $parser instanceof FormatKeywordParser,
                $parser instanceof ContentEncodingKeywordParser,
                $parser instanceof ContentMediaTypeKeywordParser,
                $parser instanceof ContentSchemaKeywordParser => null,
                $parser instanceof UniqueItemsKeywordParser => new UniqueItemsKeyword('uniqueItems', $this->limits),
                $parser instanceof EnumKeywordParser => new AllowedValuesKeyword('enum', $this->limits),
                $parser instanceof ConstKeywordParser => new AllowedValuesKeyword('const', $this->limits),
                $parser instanceof MinimumKeywordParser => new LimitKeyword('minimum'),
                $parser instanceof MaximumKeywordParser => new LimitKeyword('maximum'),
                $parser instanceof ExclusiveMinimumKeywordParser => new LimitKeyword('exclusiveMinimum'),
                $parser instanceof ExclusiveMaximumKeywordParser => new LimitKeyword('exclusiveMaximum'),
                $parser instanceof MultipleOfKeywordParser => new MultipleOfKeyword('multipleOf', $this->limits),
                $parser instanceof PatternKeywordParser => new PatternKeyword('pattern', new PatternMatcher($this->limits)),
                $parser instanceof PatternPropertiesKeywordParser => new PatternPropertiesParser(
                    'patternProperties',
                    new PatternMatcher($this->limits)
                ),
                $parser instanceof UnevaluatedPropertiesKeywordParser => new UnevaluatedKeyword('unevaluatedProperties', $this->limits),
                $parser instanceof UnevaluatedItemsKeywordParser => new UnevaluatedKeyword('unevaluatedItems', $this->limits),
                default => $parser,
            };
        }

        return array_values(array_filter($adapted));
    }
}
