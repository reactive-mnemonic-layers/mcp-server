<?php

namespace Alcedo\Rml\McpServer\Model;

/**
 * The single source of truth for the `_meta` key prefix this package reserves
 * for its own extensions (e.g. `com.alcedo-rml/rateLimit`,
 * {@see \Alcedo\Rml\McpServer\Result\SubscriptionsListenResult}'s
 * `com.alcedo-rml/pendingNotifications`) — referenced both by every producer
 * that writes a key under it and by {@see ReservedMetaTrait}, which strips it
 * from a tool's, prompt's, or resources container's own contribution, so a
 * typo or rename in one of those places can never silently drift out of sync
 * with the others.
 *
 * Not a trait constant: PHP does not allow referencing a trait's own
 * constant via the trait's name directly (only through a class that uses the
 * trait), and not every producer of a `com.alcedo-rml/*` key (e.g. {@see
 * \Alcedo\Rml\McpServer\Result\SubscriptionsListenResult}) uses {@see
 * ReservedMetaTrait} or has any other reason to.
 */
final class ReservedMetaNamespace
{
    public const string PREFIX = 'com.alcedo-rml/';
}
