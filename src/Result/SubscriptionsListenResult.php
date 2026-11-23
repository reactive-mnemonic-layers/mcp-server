<?php

namespace Alcedo\Rml\McpServer\Result;

use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\ReservedMetaNamespace;

/**
 * The result returned by the server for a "subscriptions/listen" request,
 * as defined by the MCP specification. Per the specification, this result
 * is sent only when the server tears a (necessarily long-lived) subscription
 * stream down gracefully, carrying the id of the stream being closed in
 * `_meta["io.modelcontextprotocol/subscriptionId"]`; the notifications
 * themselves are delivered as separate messages on that stream while it
 * is open.
 *
 * This package's transports have no persistent-stream support, so every
 * "subscriptions/listen" call is answered immediately with this result —
 * acknowledging, and in the same breath closing, the subscription — rather
 * than keeping a stream open over time. As an extension beyond the
 * specified shape (ignored by a conforming client, which does not expect
 * it), any notification matching the request's filter that had already
 * been recorded via a {@see \Alcedo\Rml\McpServer\Contract\NotificationEmitter}
 * is included under the `com.alcedo-rml/pendingNotifications` `_meta` key —
 * not reserved by the MCP spec itself (unlike `io.modelcontextprotocol/...`
 * keys), but reserved by this package for its own extensions, see {@see
 * \Alcedo\Rml\McpServer\Model\ReservedMetaNamespace} — so a caller of this
 * library that is aware of the limitation can still retrieve it
 * synchronously.
 */
readonly class SubscriptionsListenResult extends Result
{
    /**
     * Constructor method.
     *
     * @param string $resultType The result's type discriminator.
     * @param string|int $subscriptionId The id of the subscription stream this result closes.
     * @param Notification[] $pendingNotifications Notifications matching the request's filter
     *                                              that were already recorded when this call
     *                                              was answered.
     * @param array $meta Additional `_meta` entries, merged with the required subscription id.
     */
    public function __construct(
        string $resultType,
        private string|int $subscriptionId,
        private array $pendingNotifications = [],
        array $meta = []
    ) {
        $meta['io.modelcontextprotocol/subscriptionId'] = $subscriptionId;
        if ($pendingNotifications !== []) {
            $meta[ReservedMetaNamespace::PREFIX . 'pendingNotifications'] = $pendingNotifications;
        }

        parent::__construct($resultType, $meta);
    }

    /**
     * @return string|int The id of the subscription stream this result closes.
     */
    public function subscriptionId(): string|int
    {
        return $this->subscriptionId;
    }

    /**
     * @return Notification[] The notifications delivered alongside this result.
     */
    public function pendingNotifications(): array
    {
        return $this->pendingNotifications;
    }

    /**
     * @return array This result carries no properties beyond its required `_meta`.
     */
    public function properties(): array
    {
        return [];
    }
}
