<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;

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
     *
     * @throws ValidationException If `resourceSubscriptions` is not an array of strings.
     */
    public static function fromArray(array $data): self
    {
        $uris = $data['resourceSubscriptions'] ?? [];
        if (!is_array($uris) || !array_all($uris, static fn (mixed $uri): bool => is_string($uri))) {
            throw new ValidationException('resourceSubscriptions must be an array of strings');
        }

        return new self(
            ($data['toolsListChanged'] ?? false) === true,
            ($data['promptsListChanged'] ?? false) === true,
            ($data['resourcesListChanged'] ?? false) === true,
            array_values($uris)
        );
    }

    /**
     * @param Notification $notification The notification to check.
     *
     * @return bool Whether this filter opts in to the notification. False for any type
     *              that cannot be subscribed to.
     */
    public function matches(Notification $notification): bool
    {
        $uri = $notification->params['uri'] ?? null;

        return match ($notification->method()) {
            'notifications/tools/list_changed' => $this->toolsListChanged,
            'notifications/prompts/list_changed' => $this->promptsListChanged,
            'notifications/resources/list_changed' => $this->resourcesListChanged,
            'notifications/resources/updated' => is_string($uri) && $this->subscribesToResource($uri),
            default => false,
        };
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
     * @return array|\stdClass An object when empty, since an empty array would be encoded as
     *                         `[]` and the specification requires an object.
     */
    public function jsonSerialize(): array|\stdClass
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

        return $return === [] ? new \stdClass() : $return;
    }
}
