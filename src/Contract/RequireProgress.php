<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Progress\Progress;

/**
 * Interface for a tool that reports its progress while it runs.
 *
 * If the client asked for progress, such a tool runs in a {@see \Fiber}, and is paused while
 * a report is sent. Code in it that suspends the fiber itself, such as that of an event loop,
 * gets an exception then.
 *
 * Every run gets its own copy of the tool, because another call can start while it is paused. So
 * the tool must be safe to clone: closures and helpers it keeps that refer to itself must be made
 * again in `__clone()`, or they use the original, with the state of any other call. A destructor
 * runs for every copy, and must not release what the copies share. A tool that cannot be cloned
 * runs without progress.
 *
 * What a run changes in the tool's own properties is lost, such as a counter of a
 * {@see SelfRateLimited} tool. Keep it in an object that the tool refers to.
 */
interface RequireProgress
{
    /**
     * Called before every run of the tool.
     *
     * @param Progress $progress Takes the reports of this run. Can always be used: reports that
     *                           the client did not ask for, or cannot receive, are dropped.
     *
     * @return void
     */
    public function setProgress(Progress $progress): void;
}
