<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;

/**
 * Passes server-to-client MCP change notifications (e.g. a tool list change, a resource
 * update) from the code that detects a change to every "subscriptions/listen" stream
 * whose client asked for them.
 */
interface NotificationEmitter
{
    /**
     * Passes a notification to every current subscription whose filter matches it. One
     * that no subscription wants is dropped: a client learns the state from before it
     * subscribed by asking for it, e.g. with "tools/list".
     *
     * @param Notification $notification The notification to pass on.
     *
     * @return void
     */
    public function emit(Notification $notification): void;

    /**
     * Starts collecting notifications for one subscription. Each subscription has its own
     * queue, since every one of them must receive every notification it asked for.
     *
     * @param SubscriptionFilter $filter The notifications to collect (see {@see
     *                                   SubscriptionFilter::matches()}).
     *
     * @return NotificationQueue The notifications emitted from now on.
     */
    public function subscribe(SubscriptionFilter $filter): NotificationQueue;
}
