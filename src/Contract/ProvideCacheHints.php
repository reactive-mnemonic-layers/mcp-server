<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Utility\Cache;

/**
 * Interface for a primitive container that sets the MCP response-caching hints
 * (`ttlMs` and `cacheScope`) of the cacheable results built from what it returns.
 *
 * Implemented by a {@see \Alcedo\Rml\McpServer\Repository\ResourcesContainer}, it is
 * asked once per "resources/read", "resources/list" and "resources/templates/list"
 * request, after the container produced the contents, resources or templates of that
 * request. It is not asked when the container returns its own
 * {@see \Alcedo\Rml\McpServer\Result\Result} from `read()`: such a result is sent as
 * built, with the hints the container gave it.
 *
 * Use "private" for any response whose content depends on the caller (its user,
 * tenant or access token): "public" lets shared caches (gateways, proxies) serve the
 * response across authorization contexts.
 */
interface ProvideCacheHints
{
    /**
     * @param string $method The MCP method whose result is being built, e.g. "resources/read".
     * @param array $params The request parameters identifying the response: `uri` for
     *                      "resources/read", `cursor` for the list methods.
     *
     * @return Cache|null The caching hints for the result, or null to use the defaults
     *                    (`ttlMs` 0 and `cacheScope` "public").
     */
    public function getCacheHints(string $method, array $params): ?Cache;
}
