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
     * {@see self::MAX_STEPS}, but counted apart from them. Too much for an integer of 32 bits.
     */
    public const float MAX_NANOSECONDS = 3e9;

    /**
     * @var float How long the work took that is measured.
     */
    private float $nanoseconds = 0.0;

    /**
     * @var bool Whether nothing more may be done, whatever the counts are.
     */
    private bool $isExhausted = false;

    /**
     * @var Closure(): float Tells how many nanoseconds this process has been without a CPU, from
     *                       any starting point.
     */
    private readonly Closure $waitingTime;

    /**
     * @var float What the waiting time was when it was last taken off.
     */
    private float $waitedBefore;

    /**
     * @var int How many evaluations are running inside each other.
     */
    private int $depth = 0;

    /**
     * @var int How many evaluations were started.
     */
    private int $steps = 0;

    /**
     * @param (Closure(): float)|null $waitingTime Replaces the waiting time, for tests.
     */
    public function __construct(?Closure $waitingTime = null)
    {
        $this->waitingTime = $waitingTime ?? static function (): float {
            // Some hosts disable it. Waiting then counts as work.
            if (!function_exists('getrusage')) {
                return 0.0;
            }

            $usage = getrusage();
            $cpuTime = ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1e9
                + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) * 1e3;

            return hrtime(true) - $cpuTime;
        };
        $this->waitedBefore = ($this->waitingTime)();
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
     * @param float $nanoseconds How long it took.
     *
     * @return void
     *
     * @throws LimitExceededException If that would be too much.
     */
    public function spendTime(float $nanoseconds): void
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

        // On a busy host the process may have waited for a CPU most of the time. That is only
        // looked at here, because asking for the CPU time takes longer than most matches.
        $waited = ($this->waitingTime)();
        // Never below zero: it may also have waited during other work, whose time is not in here.
        $this->nanoseconds = max(0.0, $this->nanoseconds - max(0.0, $waited - $this->waitedBefore));
        $this->waitedBefore = $waited;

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
