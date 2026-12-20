<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Keyword;
use Opis\JsonSchema\Parsers\Keywords\PatternPropertiesKeywordParser;
use Opis\JsonSchema\Parsers\SchemaParser;

/**
 * Creates a {@see PatternPropertiesKeyword}.
 *
 * @internal
 */
final class PatternPropertiesParser extends PatternPropertiesKeywordParser
{
    /**
     * @inheritDoc
     */
    public function parse(SchemaInfo $info, SchemaParser $parser, object $shared): ?Keyword
    {
        // The parent checks the patterns and their schemas.
        return parent::parse($info, $parser, $shared) === null
            ? null
            : new PatternPropertiesKeyword((array) $this->keywordValue($info->data()));
    }
}
