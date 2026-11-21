<?php

namespace Alcedo\Rml\McpServer\Model;

/**
 * The set of change notifications a client opts in to on a
 * "subscriptions/listen" stream, as defined by the MCP specification.
 * Each entry is opt-in; a server must not deliver a notification type the
 * client did not explicitly request here.
 */
final readonly class SubscriptionFilter implements \JsonSerializable
{
    /**
     * Constructor method.
     *
     * @param bool $toolsListChanged Whether to receive "notifications/tools/list_changed".
     * @param bool $promptsListChanged Whether to receive "notifications/prompts/list_changed".
     * @param bool $resourcesListChanged Whether to receive "notifications/resources/list_changed".
     * @param string[] $resourceSubscriptions The resource URIs to receive
     *                                        "notifications/resources/updated" for.
     */
    public function __construct(
        public bool $toolsListChanged = false,
        public bool $promptsListChanged = false,
        public bool $resourcesListChanged = false,
        public array $resourceSubscriptions = []
    ) {
        // ...
    }

    /**
     * Builds a filter from the wire representation of a "subscriptions/listen" request's
     * `notifications` parameter.
     *
     * @param array $data The decoded `notifications` parameter.
     *
     * @return self
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (bool) ($data['toolsListChanged'] ?? false),
            (bool) ($data['promptsListChanged'] ?? false),
            (bool) ($data['resourcesListChanged'] ?? false),
            $data['resourceSubscriptions'] ?? []
        );
    }

    /**
     * Intersects this filter with another one, keeping only the notification types both
     * agree on. Used to compute the subset of a client's requested notifications a server
     * actually supports (see {@see \Alcedo\Rml\McpServer\Model\Notification::subscriptionsAcknowledged()}).
     *
     * @param self $supported The notification types the server supports.
     *
     * @return self
     */
    public function intersect(self $supported): self
    {
        return new self(
            $this->toolsListChanged && $supported->toolsListChanged,
            $this->promptsListChanged && $supported->promptsListChanged,
            $this->resourcesListChanged && $supported->resourcesListChanged,
            array_values(array_intersect($this->resourceSubscriptions, $supported->resourceSubscriptions))
        );
    }

    /**
     * @return bool Whether this filter opts in to the given resource URI's updates.
     */
    public function subscribesToResource(string $uri): bool
    {
        return in_array($uri, $this->resourceSubscriptions, true);
    }

    /**
     * Serializes the filter into its MCP wire representation, omitting unset optional fields.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $return = [];
        if ($this->toolsListChanged) {
            $return['toolsListChanged'] = true;
        }
        if ($this->promptsListChanged) {
            $return['promptsListChanged'] = true;
        }
        if ($this->resourcesListChanged) {
            $return['resourcesListChanged'] = true;
        }
        if ($this->resourceSubscriptions !== []) {
            $return['resourceSubscriptions'] = $this->resourceSubscriptions;
        }

        return $return;
    }
}
