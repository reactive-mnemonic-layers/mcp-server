<?php

namespace Alcedo\Rml\McpServer\Notification;

use Alcedo\Rml\McpServer\Contract\NotificationEmitter;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;

/**
 * Default {@see NotificationEmitter} implementation: holds pending
 * notifications in memory for the lifetime of the object. Suitable for a
 * single-process deployment where every "subscriptions/listen" call is
 * handled by the same {@see McpProtocol} instance that recorded the
 * change (e.g. the common case of one PHP process per request sharing a
 * container-scoped instance, or a long-running worker); a multi-process
 * deployment needs a shared-storage implementation of its own (e.g. over
 * Redis), which this package does not provide.
 */
final class InMemoryNotificationEmitter implements NotificationEmitter
{
    /**
     * @var Notification[]
     */
    private array $pending = [];

    /**
     * @inheritDoc
     */
    public function emit(Notification $notification): void
    {
        $this->pending[] = $notification;
    }

    /**
     * @inheritDoc
     */
    public function drain(SubscriptionFilter $filter): array
    {
        $matching = [];
        $remaining = [];
        foreach ($this->pending as $notification) {
            if ($this->matches($notification, $filter)) {
                $matching[] = $notification;
            } else {
                $remaining[] = $notification;
            }
        }
        $this->pending = $remaining;

        return $matching;
    }

    /**
     * @param Notification $notification The notification to check.
     * @param SubscriptionFilter $filter The filter to check it against.
     *
     * @return bool Whether the filter opts in to the notification's type.
     */
    private function matches(Notification $notification, SubscriptionFilter $filter): bool
    {
        return match ($notification->method()) {
            'notifications/tools/list_changed' => $filter->toolsListChanged,
            'notifications/prompts/list_changed' => $filter->promptsListChanged,
            'notifications/resources/list_changed' => $filter->resourcesListChanged,
            'notifications/resources/updated' => $filter->subscribesToResource((string) ($notification->params['uri'] ?? '')),
            default => false,
        };
    }
}
