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
     * What a match costs apart from the time in PHP's matcher, in nanoseconds. For short texts,
     * that is most of it.
     */
    private const int OVERHEAD = 500;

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
        // The library goes on with other patterns while an exception is on its way.
        $this->limits->spend(0);

        $start = hrtime(true);
        $result = preg_match(Helper::patternToRegex($pattern), $text);
        // PHP only limits a single match. The time is all that tells how much work one was.
        $this->limits->spendTime(hrtime(true) - $start + self::OVERHEAD);
        if ($result === false) {
            $this->limits->exhaust();
        }

        return $result === 1;
    }
}
