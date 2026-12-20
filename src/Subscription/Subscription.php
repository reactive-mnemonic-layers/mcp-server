<?php

namespace Alcedo\Rml\McpServer\Subscription;

use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Contract\NotificationQueue;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;
use Alcedo\Rml\McpServer\Result\SubscriptionsListenResult;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * One "subscriptions/listen" stream, independent of the transport that carries it: it
 * decides which messages are sent and in which order, and the transport sends them.
 *
 * {@see self::next()} gives the acknowledgment first, then the notifications as they
 * come, each marked with the subscription's id. The server ends a subscription with {@see
 * self::end()}, which gives the response to the original request; when the client ends it,
 * {@see self::cancel()} makes sure that nothing more is sent.
 */
final class Subscription
{
    /**
     * @var int|string|null The id of the request that opened the subscription, once open.
     */
    private int|string|null $id = null;

    /**
     * @var int The time the subscription was opened at, in nanoseconds.
     */
    private int $openedAt = 0;

    /**
     * @var bool Whether the acknowledgment was returned.
     */
    private bool $acknowledged = false;

    /**
     * @var bool Whether the subscription has ended, by either side.
     */
    private bool $ended = false;

    /**
     * @param SubscriptionFilter $filter The notifications the server agreed to send.
     * @param NotificationQueue $queue Where the notifications come from.
     * @param int $pollIntervalMs How long a transport should wait between two calls of
     *                            {@see self::next()} that give nothing.
     * @param int|null $maxDurationMs How long after opening the server ends the
     *                                subscription, or null for never.
     * @param array $resultMeta The `_meta` entries of the response that ends the subscription.
     * @param LoggerInterface|null $logger Records a failure of the queue.
     */
    public function __construct(
        public readonly SubscriptionFilter $filter,
        private readonly NotificationQueue $queue,
        public readonly int $pollIntervalMs = 500,
        private readonly ?int $maxDurationMs = null,
        private readonly array $resultMeta = [],
        private readonly ?LoggerInterface $logger = null
    ) {
        // ...
    }

    /**
     * Releases the queue of a subscription that was dropped without being ended.
     */
    public function __destruct()
    {
        $this->cancel();
    }

    /**
     * Opens the subscription under the id of its request, which every message carries.
     *
     * @param int|string $id The JSON-RPC id of the "subscriptions/listen" request.
     *
     * @return void
     */
    public function open(int|string $id): void
    {
        $this->id = $id;
        $this->openedAt = hrtime(true);
    }

    /**
     * @return int|string The id of the request that opened the subscription.
     *
     * @throws \LogicException If the subscription is not open yet.
     */
    public function id(): int|string
    {
        return $this->id ?? throw new \LogicException('The subscription is not open');
    }

    /**
     * Returns the messages to send now, without waiting for any. A {@see Response} among
     * them is always the last message of the subscription.
     *
     * @return array<Notification|Response> Empty if there is nothing to send.
     *
     * @throws \LogicException If the subscription is not open yet.
     */
    public function next(): array
    {
        $id = $this->id();
        if ($this->ended) {
            return [];
        }
        if (!$this->acknowledged) {
            $this->acknowledged = true;

            return [Notification::subscriptionsAcknowledged($this->filter)->withSubscriptionId($id)];
        }

        try {
            $messages = [];
            foreach ($this->queue->drain() as $notification) {
                // Checked here too: the client must not receive anything it did not ask
                // for, whatever an application's own queue returns.
                if ($this->filter->matches($notification)) {
                    $messages[] = $notification->withSubscriptionId($id);
                }
            }
        } catch (\Throwable $exception) {
            // Ending it tells the client to subscribe again, instead of leaving it waiting
            // for notifications that never come.
            $this->logFailure('Subscription ended: its notifications cannot be read', $exception);

            return array_filter([$this->end()]);
        }

        if ($this->maxDurationMs !== null && hrtime(true) - $this->openedAt >= $this->maxDurationMs * 1_000_000) {
            $messages[] = $this->end();
        }

        return $messages;
    }

    /**
     * Ends the subscription on the server's side.
     *
     * @return Response|null The response to send as the last message, or null if the
     *                       subscription has already ended.
     */
    public function end(): ?Response
    {
        if ($this->ended) {
            return null;
        }
        $this->cancel();

        return $this->closingResponse();
    }

    /**
     * Ends the subscription on the client's side, or because the client is gone: nothing
     * more is sent for it.
     *
     * @return void
     */
    public function cancel(): void
    {
        if ($this->ended) {
            return;
        }
        $this->ended = true;

        try {
            $this->queue->close();
        } catch (\Throwable $exception) {
            $this->logFailure('Cannot close the queue of a subscription', $exception);
        }
    }

    /**
     * @return bool Whether the subscription has ended, by either side.
     */
    public function hasEnded(): bool
    {
        return $this->ended;
    }

    /**
     * @return Response The response to the request that opened the subscription. It is sent
     *                  only when the server ends the subscription (see {@see self::end()}).
     */
    public function closingResponse(): Response
    {
        return new Response(
            result: new SubscriptionsListenResult('complete', $this->id(), $this->resultMeta),
            id: $this->id()
        );
    }

    /**
     * Logs a failure of the queue, best-effort: a failing logger must not break the stream.
     *
     * @param string $message What failed.
     * @param \Throwable $exception The failure.
     *
     * @return void
     */
    private function logFailure(string $message, \Throwable $exception): void
    {
        try {
            $this->logger?->log(LogLevel::ERROR, $message, ['exception' => $exception]);
        } catch (\Throwable) {
            // Deliberately ignored, see above.
        }
    }
}
