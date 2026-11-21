<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;

/**
 * Records server-to-client MCP change notifications (e.g. a tool list
 * change, a resource update) and makes the ones matching a client's {@see
 * SubscriptionFilter} retrievable, decoupling the code that detects a
 * change (a tools/prompts/resources container) from the code that
 * delivers it to a client (a "subscriptions/listen" call).
 *
 * This package's transports are synchronous request/response (no
 * persistent stream), so {@see self::drain()} is necessarily a polling
 * retrieval rather than a live push; see {@see
 * \Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure} for how it is
 * used.
 */
interface NotificationEmitter
{
    /**
     * Records a notification to be delivered to clients subscribed to its type.
     *
     * @param Notification $notification The notification to record.
     *
     * @return void
     */
    public function emit(Notification $notification): void;

    /**
     * Retrieves, and removes, every previously emitted notification matching the given
     * filter.
     *
     * @param SubscriptionFilter $filter The notification types to retrieve.
     *
     * @return Notification[]
     */
    public function drain(SubscriptionFilter $filter): array;
}
