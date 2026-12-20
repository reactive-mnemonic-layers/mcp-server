<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Model\Notification;

/**
 * The notifications waiting for one subscription, created by {@see
 * NotificationEmitter::subscribe()}.
 */
interface NotificationQueue
{
    /**
     * Returns the notifications emitted since the last call, oldest first, and forgets
     * them. Called repeatedly while the subscription is open, so it must not block.
     *
     * @return Notification[]
     */
    public function drain(): array;

    /**
     * Releases whatever the queue holds. Called when the subscription ends; nothing is
     * drained afterwards.
     *
     * @return void
     */
    public function close(): void;
}
