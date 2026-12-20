<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Helper;

/**
 * Matches texts against the patterns of a schema.
 *
 * @internal
 */
final readonly class PatternMatcher
{
    /**
     * How many nanoseconds of matching are worth one evaluation. About what one takes.
     */
    private const int NANOSECONDS_PER_STEP = 10_000;

    /**
     * @param ValidationLimits $limits The limits of the current validation.
     */
    public function __construct(private ValidationLimits $limits)
    {
        // ...
    }

    /**
     * @param string $pattern The pattern, as it is in the schema.
     * @param string $text The text, which a client may have chosen.
     *
     * @return bool
     *
     * @throws LimitExceededException If PHP gives up, as for a long text that needs a lot of
     *                                backtracking. Taken for "no match", a client could get past
     *                                a pattern under "not" that way. Also if all matches together
     *                                take too long.
     */
    public function matches(string $pattern, string $text): bool
    {
        $start = hrtime(true);
        $result = preg_match(Helper::patternToRegex($pattern), $text);
        // PHP only limits a single match. The time is all that tells how much work one was.
        $this->limits->spend(intdiv(hrtime(true) - $start, self::NANOSECONDS_PER_STEP));
        if ($result === false) {
            throw new LimitExceededException('The value takes too much work to validate');
        }

        return $result === 1;
    }
}
