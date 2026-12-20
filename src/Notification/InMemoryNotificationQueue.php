<?php

namespace Alcedo\Rml\McpServer\Notification;

use Alcedo\Rml\McpServer\Contract\NotificationQueue;
use Alcedo\Rml\McpServer\Model\Notification;

/**
 * The queue {@see InMemoryNotificationEmitter} fills for one subscription.
 *
 * @internal
 */
final class InMemoryNotificationQueue implements NotificationQueue
{
    /**
     * @var Notification[]
     */
    private array $pending = [];

    /**
     * @var bool Whether the subscription has ended.
     */
    private bool $closed = false;

    /**
     * @param Notification $notification The notification to add, ignored once closed.
     *
     * @return void
     */
    public function push(Notification $notification): void
    {
        if (!$this->closed) {
            $this->pending[] = $notification;
        }
    }

    /**
     * @inheritDoc
     */
    public function drain(): array
    {
        $pending = $this->pending;
        $this->pending = [];

        return $pending;
    }

    /**
     * @inheritDoc
     */
    public function close(): void
    {
        $this->closed = true;
        $this->pending = [];
    }
}
