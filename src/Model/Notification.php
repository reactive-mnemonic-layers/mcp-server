<?php

namespace Alcedo\Rml\McpServer\Model;

/**
 * A server-to-client JSON-RPC notification, as defined by the MCP
 * specification (e.g. "notifications/tools/list_changed",
 * "notifications/resources/updated"). Unlike a {@see
 * \Alcedo\Rml\McpServer\Result\Result}, a notification carries no `id` and
 * is not a response to any particular request.
 */
final readonly class Notification implements \JsonSerializable
{
    /**
     * Constructor method.
     *
     * @param string $method The notification's JSON-RPC method, e.g.
     *                        "notifications/tools/list_changed".
     * @param array $params The notification's parameters, omitted from the wire
     *                       representation when empty.
     */
    public function __construct(public string $method, public array $params = [])
    {
        // ...
    }

    /**
     * @return self A "notifications/tools/list_changed" notification.
     */
    public static function toolsListChanged(): self
    {
        return new self('notifications/tools/list_changed');
    }

    /**
     * @return self A "notifications/prompts/list_changed" notification.
     */
    public static function promptsListChanged(): self
    {
        return new self('notifications/prompts/list_changed');
    }

    /**
     * @return self A "notifications/resources/list_changed" notification.
     */
    public static function resourcesListChanged(): self
    {
        return new self('notifications/resources/list_changed');
    }

    /**
     * @param string $uri The updated resource's uri.
     *
     * @return self A "notifications/resources/updated" notification for the given resource.
     */
    public static function resourceUpdated(string $uri): self
    {
        return new self('notifications/resources/updated', ['uri' => $uri]);
    }

    /**
     * @param SubscriptionFilter $acknowledged The subset of the client's requested
     *                                         notification types the server agreed to honor.
     *
     * @return self A "notifications/subscriptions/acknowledged" notification.
     */
    public static function subscriptionsAcknowledged(SubscriptionFilter $acknowledged): self
    {
        return new self('notifications/subscriptions/acknowledged', ['notifications' => $acknowledged]);
    }

    /**
     * @param int|string $requestId The id of the "subscriptions/listen" request whose
     *                              subscription the server has ended. A server must not
     *                              send this notification for any other request.
     *
     * @return self A "notifications/cancelled" notification.
     */
    public static function cancelled(int|string $requestId): self
    {
        return new self('notifications/cancelled', ['requestId' => $requestId]);
    }

    /**
     * Marks the notification as part of a subscription, as every message of one must be,
     * so that the client can tell its subscriptions apart.
     *
     * @param int|string $subscriptionId The id of the "subscriptions/listen" request.
     *
     * @return self A copy that keeps any other `_meta` entries.
     */
    public function withSubscriptionId(int|string $subscriptionId): self
    {
        $meta = $this->params['_meta'] ?? [];
        $meta = ['io.modelcontextprotocol/subscriptionId' => $subscriptionId] + (is_array($meta) ? $meta : []);

        return new self($this->method, ['_meta' => $meta] + $this->params);
    }

    /**
     * @return string The notification's JSON-RPC method.
     */
    public function method(): string
    {
        return $this->method;
    }

    /**
     * Serializes the notification into its MCP wire representation, omitting `params`
     * when it carries none.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $return = ['jsonrpc' => '2.0', 'method' => $this->method];
        if ($this->params !== []) {
            $return['params'] = $this->params;
        }

        return $return;
    }
}
