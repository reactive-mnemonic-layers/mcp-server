<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Helper;

/**
 * Matches texts against the patterns of a schema.
 *
 * @internal
 */
final class PatternMatcher
{
    /**
     * @param string $pattern The pattern, as it is in the schema.
     * @param string $text The text, which a client may have chosen.
     *
     * @return bool
     *
     * @throws LimitExceededException If PHP gives up, as for a long text that needs a lot of
     *                                backtracking. Taken for "no match", a client could get past
     *                                a pattern under "not" that way.
     */
    public static function matches(string $pattern, string $text): bool
    {
        $result = preg_match(Helper::patternToRegex($pattern), $text);
        if ($result === false) {
            throw new LimitExceededException('The value takes too much work to validate');
        }

        return $result === 1;
    }
}
