<?php

namespace Alcedo\Rml\McpServer\Progress;

use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Transport\BaseTransport;

/**
 * Takes the progress reports of one run of a tool, and drops those that must not be sent.
 */
final class Progress
{
    /**
     * @var int|float|null The progress reported last.
     */
    private int|float|null $last = null;

    /**
     * @param int|string|null $token What the client recognizes the notifications by, or null
     *                               if it did not ask for any.
     * @param (\Closure(Notification): void)|null $send Sends a notification, or null to drop
     *                                                  every report.
     */
    public function __construct(private readonly int|string|null $token = null, private ?\Closure $send = null)
    {
        // ...
    }

    /**
     * @param array $_meta The `_meta` bag of a request.
     *
     * @return int|string|null The client's progress token, or null without a valid one.
     */
    public static function tokenFrom(array $_meta): int|string|null
    {
        $token = $_meta['progressToken'] ?? null;
        if (is_float($token) && floor($token) === $token && abs($token) <= BaseTransport::MAX_SAFE_INTEGER) {
            // Some clients write integers as 1.0; request ids are read the same way.
            $token = (int) $token;
        }

        return is_int($token) || is_string($token) ? $token : null;
    }

    /**
     * Tells the client how far the tool is. Does nothing if the client did not ask for it, or
     * after the tool has ended.
     *
     * Every report is sent, so a tool with many small steps should not report each of them.
     *
     * If the client is gone, the tool ends here: its `finally` blocks run, but no `catch`.
     *
     * @param int|float $progress How much is done, in any unit. MCP requires it to increase, so
     *                            a report that is not higher than the last one is dropped.
     * @param int|float|null $total How much there is to do, if known.
     * @param string|null $message What the tool is doing, for people.
     *
     * @return void
     */
    public function report(int|float $progress, int|float|null $total = null, ?string $message = null): void
    {
        // JSON has neither INF nor NAN.
        if ($this->send === null
            || !is_finite($progress)
            || ($this->last !== null && $progress <= $this->last)
        ) {
            return;
        }

        $this->last = $progress;
        $params = ['progressToken' => $this->token, 'progress' => $progress];
        if ($total !== null && is_finite($total)) {
            $params['total'] = $total;
        }
        if ($message !== null) {
            $params['message'] = $message;
        }
        ($this->send)(new Notification('notifications/progress', $params));
    }

    /**
     * Drops every later report. MCP forbids them once the request is answered.
     *
     * @internal
     *
     * @return void
     */
    public function close(): void
    {
        $this->send = null;
    }
}
