<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Keywords\PatternPropertiesKeyword as LibraryKeyword;
use Traversable;

/**
 * Checks "patternProperties". The library takes a name that PHP cannot finish matching for one
 * that does not match, see {@see PatternMatcher}.
 *
 * @internal
 */
final class PatternPropertiesKeyword extends LibraryKeyword
{
    /**
     * @param array<bool|object> $value The schemas by pattern.
     * @param PatternMatcher $matcher Matches the names of the current validation.
     */
    public function __construct(array $value, private readonly PatternMatcher $matcher)
    {
        parent::__construct($value);
    }

    /**
     * @inheritDoc
     */
    protected function matchedProperties(string $pattern, array $props, array &$checked): Traversable
    {
        foreach ($props as $prop) {
            if ($this->matcher->matches($pattern, (string) $prop)) {
                $checked[$prop] = true;
                yield $prop;
            }
        }
    }
}
