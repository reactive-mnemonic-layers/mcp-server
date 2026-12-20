<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Keyword;
use Opis\JsonSchema\Keywords\ErrorTrait;
use Opis\JsonSchema\Parsers\Keywords\PatternKeywordParser;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;

/**
 * Checks "pattern". The library takes a text that PHP cannot finish matching for one that does
 * not match, see {@see PatternMatcher}.
 *
 * @internal
 */
final class PatternKeyword extends PatternKeywordParser implements Keyword
{
    use ErrorTrait;

    /**
     * @param string $keyword "pattern".
     * @param PatternMatcher $matcher Matches the values of the current validation.
     */
    public function __construct(string $keyword, private readonly PatternMatcher $matcher)
    {
        parent::__construct($keyword);
    }

    /**
     * @inheritDoc
     */
    public function parse(SchemaInfo $info, SchemaParser $parser, object $shared): ?Keyword
    {
        // The parent checks the pattern.
        return parent::parse($info, $parser, $shared) === null ? null : $this;
    }

    /**
     * @inheritDoc
     */
    public function validate(ValidationContext $context, Schema $schema): ?ValidationError
    {
        $pattern = $schema->info()->data()->{$this->keyword};

        return $this->matcher->matches($pattern, $context->currentData())
            ? null
            : $this->error($schema, $context, 'pattern', 'Must match the pattern', ['pattern' => $pattern]);
    }
}
