<?php

namespace Alcedo\Rml\McpServer\Progress;

use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Result\Result;
use Closure;
use Fiber;
use FiberError;
use LogicException;
use Throwable;

/**
 * One run of a tool that reports progress, independent of the transport that carries it.
 *
 * The tool runs in a fiber, which is paused at every report. {@see self::next()} lets it go on
 * until there is something to send: the reports, and at last the response. That way the
 * response can be an HTTP body that is only read after the request was handled.
 */
final class ToolRun
{
    /**
     * @var Progress What the tool reports to.
     */
    public readonly Progress $progress;

    /**
     * @var Fiber|null The tool, or null once it has ended.
     */
    private ?Fiber $fiber;

    /**
     * @var Notification[] The reports that were not returned yet.
     */
    private array $reports = [];

    /**
     * @var (Closure(): Result)|null Returns what the tool returned, or throws what it threw, once it
     *                               has ended.
     */
    private ?Closure $outcome = null;

    /**
     * @var (Closure(Closure(): Result): Response)|null Makes the response of the outcome.
     */
    private ?Closure $respond = null;

    /**
     * @var Response|null The response, once it was returned.
     */
    private ?Response $response = null;

    /**
     * @var bool Whether there is nothing more to send.
     */
    private bool $ended = false;

    /**
     * @param int|string $token The client's progress token.
     * @param Closure(): Result $task Runs the tool.
     * @param (Closure(Throwable): Result)|null $failed Makes the result of a tool that had to be
     *                                                  stopped, or throws. Without it, the reason
     *                                                  is thrown.
     */
    public function __construct(int|string $token, Closure $task, private readonly ?Closure $failed = null)
    {
        $this->fiber = new Fiber($task);
        $this->progress = new Progress($token, $this->add(...));
    }

    /**
     * Runs the tool until its first report.
     *
     * @return Result|null The result if the tool ended without a report. Otherwise null: then the
     *                     rest comes from {@see self::next()}.
     *
     * @throws Throwable What the tool threw, if it did so without a report.
     */
    public function start(): ?Result
    {
        $this->advance();
        if ($this->outcome === null || $this->reports !== []) {
            return null;
        }

        $this->ended = true;

        return ($this->outcome)();
    }

    /**
     * @internal
     *
     * @param Closure(Closure(): Result): Response $respond Makes the response. Its argument
     *                                                      returns the result or throws.
     *
     * @return void
     */
    public function respondWith(Closure $respond): void
    {
        $this->respond = $respond;
    }

    /**
     * Returns the next messages to send. Lets the tool go on first if there are none, until its
     * next report or its end.
     *
     * @return array<Notification|Response> The response is always the last message. Empty only
     *                                      after it, or after {@see self::cancel()}.
     */
    public function next(): array
    {
        if ($this->reports === [] && $this->outcome === null && !$this->ended) {
            $this->advance();
        }
        if ($this->reports !== []) {
            $reports = $this->reports;
            $this->reports = [];

            return $reports;
        }
        if ($this->ended || $this->respond === null) {
            return [];
        }

        $this->ended = true;

        return [$this->response = ($this->respond)($this->outcome)];
    }

    /**
     * @return bool Whether {@see self::next()} has nothing more to return.
     */
    public function hasEnded(): bool
    {
        return $this->ended;
    }

    /**
     * @return Response|null The response, once {@see self::next()} has returned it.
     */
    public function response(): ?Response
    {
        return $this->response;
    }

    /**
     * Stops the tool where it is paused, because the client is gone or has cancelled the
     * request. Its `finally` blocks run. Nothing more is sent.
     *
     * @return void
     */
    public function cancel(): void
    {
        $this->ended = true;
        $this->reports = [];
        $this->stop();
    }

    /**
     * Destroys the fiber, so that the `finally` blocks of the tool run.
     *
     * @return void
     */
    private function stop(): void
    {
        // First, since a fiber that is being destroyed cannot be paused by a report.
        $this->progress->close();
        try {
            $this->fiber = null;
        } catch (Throwable) {
            // From a "finally" block of the tool. There is nobody left to tell.
        }
    }

    /**
     * Takes a report of the tool, and pauses it.
     *
     * @param Notification $report The report.
     *
     * @return void
     */
    private function add(Notification $report): void
    {
        $this->reports[] = $report;
        // A tool may run parts of itself in other fibers. Pausing one of those would hand
        // control to the tool, so their reports wait until the tool reports itself or ends.
        if (Fiber::getCurrent() === $this->fiber) {
            try {
                Fiber::suspend($this);
            } catch (FiberError) {
                // PHP is destroying the fiber, and this is a "finally" block of the tool, whose
                // rest must still run.
            }
        }
    }

    /**
     * Lets the tool run until it reports something or ends.
     *
     * @return void
     */
    private function advance(): void
    {
        $fiber = $this->fiber;
        try {
            $reason = $fiber->isStarted() ? $fiber->resume() : $fiber->start();
            if (!$fiber->isTerminated() && $reason !== $this) {
                // Whoever was to resume it, such as an event loop, is not what gets control here.
                $reason = $fiber->throw(new LogicException(
                    'A tool that reports progress cannot suspend its own fiber'
                ));
            }
            if (!$fiber->isTerminated() && $reason !== $this) {
                // It caught that and suspended again. Telling it once more could go on forever.
                unset($fiber);
                $this->stop();
                $reason = new LogicException(
                    'A tool that reports progress suspended its own fiber again, and was stopped'
                );
                $failed = $this->failed;
                $this->outcome = static fn (): Result => $failed !== null ? $failed($reason) : throw $reason;

                return;
            }
            if (!$fiber->isTerminated()) {
                return;
            }
            $result = $fiber->getReturn();
            $this->outcome = static fn (): Result => $result;
        } catch (Throwable $exception) {
            $this->outcome = static fn (): Result => throw $exception;
        }
        $this->progress->close();
        $this->fiber = null;
    }
}
