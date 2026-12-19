<?php

namespace Alcedo\Rml\McpServer\Notification;

use Alcedo\Rml\McpServer\Contract\NotificationEmitter;
use Alcedo\Rml\McpServer\Contract\NotificationQueue;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;

/**
 * Default {@see NotificationEmitter}, for a server that runs in one process, such as a
 * stdio server: a notification only reaches the subscriptions of the process it is
 * emitted in. Where every request has its own process (e.g. PHP-FPM), the process holding
 * a stream open never sees what another one emits; that needs an implementation over
 * shared storage, such as Redis.
 */
final class InMemoryNotificationEmitter implements NotificationEmitter
{
    /**
     * @var \WeakMap<InMemoryNotificationQueue, SubscriptionFilter> Weak, so that a queue
     *      whose subscription is gone without being closed does not keep growing.
     */
    private \WeakMap $queues;

    /**
     * Creates an emitter without any subscriptions.
     */
    public function __construct()
    {
        $this->queues = new \WeakMap();
    }

    /**
     * @inheritDoc
     */
    public function emit(Notification $notification): void
    {
        foreach ($this->queues as $queue => $filter) {
            if ($filter->matches($notification)) {
                $queue->push($notification);
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function subscribe(SubscriptionFilter $filter): NotificationQueue
    {
        $queue = new InMemoryNotificationQueue();
        $this->queues[$queue] = $filter;

        return $queue;
    }
}
