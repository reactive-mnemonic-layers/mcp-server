<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

/**
 * Counts the work of one validation. A schema can take exponentially more work than its
 * size suggests (nested "anyOf"), or never end (a "$ref" to itself).
 *
 * @internal
 */
final class ValidationLimits
{
    /**
     * How many subschemas may be evaluated inside each other.
     */
    public const int MAX_DEPTH = 256;

    /**
     * How many subschemas may be evaluated in total. Takes up to a few seconds. A list of
     * 100,000 numbers takes about a third of it.
     */
    public const int MAX_STEPS = 300_000;

    /**
     * @var int How many evaluations are running inside each other.
     */
    private int $depth = 0;

    /**
     * @var int How many evaluations were started.
     */
    private int $steps = 0;

    /**
     * Called before a subschema is evaluated.
     *
     * @return void
     *
     * @throws LimitExceededException If that would be one too many.
     */
    public function enter(): void
    {
        $this->depth++;
        $this->spend(1);
    }

    /**
     * Called for work that grows with the size of a value.
     *
     * @param int $steps How many evaluations it is worth.
     *
     * @return void
     *
     * @throws LimitExceededException If that would be too many.
     */
    public function spend(int $steps): void
    {
        $this->steps += $steps;
        if ($this->depth > self::MAX_DEPTH || $this->steps > self::MAX_STEPS) {
            throw new LimitExceededException('The value takes too much work to validate');
        }
    }

    /**
     * Called after a subschema was evaluated.
     *
     * @return void
     */
    public function leave(): void
    {
        $this->depth--;
    }
}
