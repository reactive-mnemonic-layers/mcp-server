<?php

namespace Alcedo\Rml\McpServer\Model;

/**
 * Merges a tool's, prompt's, or resources container's own contributed `_meta`
 * into a result's `_meta` bag, stripping the `com.alcedo-rml/` namespace this
 * package reserves for its own `_meta` extensions first (e.g.
 * `com.alcedo-rml/rateLimit`, {@see \Alcedo\Rml\McpServer\Result\SubscriptionsListenResult}'s
 * `com.alcedo-rml/pendingNotifications`), so none of them can forge an entry
 * under a key this package itself owns the meaning of.
 *
 * Shared by every procedure that merges a {@see \Alcedo\Rml\McpServer\Contract\ProvideMeta}-style
 * contribution into the result's `_meta` via `$meta += ...` — that merge
 * only protects a key already set on the left-hand side, so a contribution
 * reaching this namespace must always be filtered before merging, not just
 * when this package happens to have already set the specific key itself.
 *
 * {@see self::mergeProvidedMeta()} is the one entry point every consumer
 * should reach for: writing `$meta += $provided;` directly next to it, by
 * memory rather than re-deriving why the filter exists, would silently
 * reopen exactly the forgery this trait exists to close.
 */
trait ReservedMetaTrait
{
    /**
     * @param array $meta The result's `_meta` bag, updated in place.
     * @param array $providedMeta The tool/prompt/resources container's own
     *                             contributed `_meta` entries.
     *
     * @return void
     */
    private function mergeProvidedMeta(array &$meta, array $providedMeta): void
    {
        $meta += $this->withoutReservedMetaKeys($providedMeta);
    }

    /**
     * Matches case-insensitively: `_meta` keys are otherwise free-form strings, and
     * nothing requires a contribution to spell this namespace with the exact casing
     * this package itself happens to use, so a differently-cased lookalike (e.g.
     * `Com.Alcedo-Rml/rateLimit`) must be caught too, not just an exact match.
     *
     * @param array $meta The tool/prompt/resources container's own contributed
     *                     `_meta` entries.
     *
     * @return array $meta, with every {@see ReservedMetaNamespace::PREFIX}-prefixed
     *               key removed.
     */
    private function withoutReservedMetaKeys(array $meta): array
    {
        return array_filter(
            $meta,
            static fn (int|string $key): bool => !(is_string($key) && stripos($key, ReservedMetaNamespace::PREFIX) === 0),
            ARRAY_FILTER_USE_KEY
        );
    }
}
