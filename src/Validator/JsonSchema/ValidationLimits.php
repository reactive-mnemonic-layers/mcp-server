<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Closure;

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
     * How long work may take in total whose amount only shows in its time. About as long as
     * {@see self::MAX_STEPS}, but counted apart from them.
     */
    public const int MAX_NANOSECONDS = 3_000_000_000;

    /**
     * @var int How long the work took that is measured.
     */
    private int $nanoseconds = 0;

    /**
     * @var bool Whether nothing more may be done, whatever the counts are.
     */
    private bool $isExhausted = false;

    /**
     * @var Closure(): int Tells how many nanoseconds this process has been running on a CPU.
     */
    private readonly Closure $cpuTime;

    /**
     * @var int What the CPU time was when the validation began.
     */
    private readonly int $startedAt;

    /**
     * @var int How many evaluations are running inside each other.
     */
    private int $depth = 0;

    /**
     * @var int How many evaluations were started.
     */
    private int $steps = 0;

    /**
     * @param (Closure(): int)|null $cpuTime Replaces the CPU time of the process, for tests.
     */
    public function __construct(?Closure $cpuTime = null)
    {
        $this->cpuTime = $cpuTime ?? static function (): int {
            $usage = getrusage();

            return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000_000
                + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) * 1_000;
        };
        $this->startedAt = ($this->cpuTime)();
    }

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
        if ($this->isExhausted || $this->depth > self::MAX_DEPTH || $this->steps > self::MAX_STEPS) {
            $this->exhaust();
        }
    }

    /**
     * Called for work whose amount only shows in the time it takes.
     *
     * @param int $nanoseconds How long it took.
     *
     * @return void
     *
     * @throws LimitExceededException If that would be too much.
     */
    public function spendTime(int $nanoseconds): void
    {
        $this->nanoseconds += $nanoseconds;
        if ($this->isExhausted || $this->isOutOfTime()) {
            $this->exhaust();
        }
    }

    /**
     * Ends the validation. Every later call for work fails too, so that nothing goes on while the
     * exception is on its way.
     *
     * @return never
     *
     * @throws LimitExceededException Always.
     */
    public function exhaust(): never
    {
        $this->isExhausted = true;

        throw new LimitExceededException('The value takes too much work to validate');
    }

    /**
     * @return bool Whether the time for work that is measured is used up.
     */
    private function isOutOfTime(): bool
    {
        if ($this->nanoseconds <= self::MAX_NANOSECONDS) {
            return false;
        }

        // On a busy host the process may have waited for a CPU most of the time. The CPU time is
        // not used in the first place, because asking for it takes longer than most matches.
        $this->nanoseconds = min($this->nanoseconds, ($this->cpuTime)() - $this->startedAt);

        return $this->nanoseconds > self::MAX_NANOSECONDS;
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
