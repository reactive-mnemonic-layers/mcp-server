<?php

namespace Alcedo\Rml\McpServer\Result;

/**
 * The result of a "subscriptions/listen" request. It is sent only when the server ends the
 * subscription, as its last message, and carries nothing but the subscription's id in
 * `_meta["io.modelcontextprotocol/subscriptionId"]`. The acknowledgment and the
 * notifications are messages of their own (see {@see
 * \Alcedo\Rml\McpServer\Subscription\Subscription}).
 */
readonly class SubscriptionsListenResult extends Result
{
    /**
     * Constructor method.
     *
     * @param string $resultType The result's type discriminator.
     * @param string|int $subscriptionId The id of the subscription this result ends: the
     *                                   JSON-RPC id of its "subscriptions/listen" request.
     * @param array $meta Additional `_meta` entries, merged with the required subscription id.
     */
    public function __construct(string $resultType, private string|int $subscriptionId, array $meta = [])
    {
        $meta['io.modelcontextprotocol/subscriptionId'] = $subscriptionId;

        parent::__construct($resultType, $meta);
    }

    /**
     * @return string|int The id of the subscription this result ends.
     */
    public function subscriptionId(): string|int
    {
        return $this->subscriptionId;
    }

    /**
     * @return array This result carries no properties beyond its required `_meta`.
     */
    public function properties(): array
    {
        return [];
    }
}
