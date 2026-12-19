<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Parsers\Drafts\Draft07;
use Opis\JsonSchema\Parsers\Drafts\Draft202012;
use Opis\JsonSchema\Parsers\KeywordParser;
use Opis\JsonSchema\Parsers\Keywords\ContentEncodingKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\ContentMediaTypeKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\ContentSchemaKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\FormatKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\UniqueItemsKeywordParser;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Parsers\Vocabulary;
use Opis\JsonSchema\Schema;

/**
 * Reads schemas the way this package needs them: each subschema counts towards the limits,
 * and keywords that only describe a value ("format" and "content…") are not enforced.
 *
 * @internal
 */
final class LimitedSchemaParser extends SchemaParser
{
    /**
     * @param ValidationLimits $limits The limits of the current validation.
     */
    public function __construct(private readonly ValidationLimits $limits)
    {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    public function parseSchema(SchemaInfo $info): Schema
    {
        return new LimitedSchema(parent::parseSchema($info), $this->limits);
    }

    /**
     * @inheritDoc
     */
    protected function getDrafts(?Vocabulary $extraVocabulary): array
    {
        // Without the extra vocabulary, which has the library's own additions to the standard.
        return [
            '07' => new class extends Draft07 {
                protected function getKeywordParsers(): array
                {
                    return LimitedSchemaParser::adaptKeywords(parent::getKeywordParsers());
                }
            },
            '2020-12' => new class extends Draft202012 {
                protected function getKeywordParsers(): array
                {
                    return LimitedSchemaParser::adaptKeywords(parent::getKeywordParsers());
                }
            },
        ];
    }

    /**
     * @param KeywordParser[] $parsers The keywords of a dialect.
     *
     * @return KeywordParser[] The keywords as this package handles them.
     */
    public static function adaptKeywords(array $parsers): array
    {
        $adapted = [];
        foreach ($parsers as $parser) {
            if ($parser instanceof FormatKeywordParser
                || $parser instanceof ContentEncodingKeywordParser
                || $parser instanceof ContentMediaTypeKeywordParser
                || $parser instanceof ContentSchemaKeywordParser
            ) {
                continue;
            }
            $adapted[] = $parser instanceof UniqueItemsKeywordParser ? new UniqueItemsKeyword('uniqueItems') : $parser;
        }

        return $adapted;
    }
}
