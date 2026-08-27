<?php

namespace Alcedo\Rml\McpServer\Result\Tool;

use Alcedo\Rml\McpServer\Contract\Model;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Utility\CacheTrait;
use Alcedo\Rml\McpServer\Result\Result;

/**
 * The result returned by the server for a tools/list request, as defined
 * by the MCP specification.
 *
 * The constructor validates that every tool is a Tool instance.
 */
readonly class ListToolsResult extends Result implements Model
{
    use CacheTrait;

    /**
     * Constructor method.
     *
     * @param string $resultType The type of the result, as defined by the MCP specification.
     * @param Tool[] $tools The tools available on the server.
     * @param string|null $nextCursor An opaque token representing the pagination position after
     *                                the last returned result. If present, there may be more
     *                                results available.
     * @param int $ttlMs A hint indicating how long, in milliseconds, the client MAY cache this
     *                    response before re-fetching.
     * @param string $cacheScope The intended scope of the cached response, "public" or "private".
     * @param array $meta The result's `_meta` bag, included in the serialized output when non-empty.
     */
    public function __construct(
        string $resultType,
        private array $tools,
        private ?string $nextCursor = null,
        int $ttlMs = 0,
        string $cacheScope = 'public',
        private array $meta = []
    ) {
        $this->initCache($ttlMs, $cacheScope);

        parent::__construct($resultType);
    }

    public function properties(): array
    {
        $properties = [
            'tools' => $this->tools,
        ];
        if ($this->nextCursor !== null) {
            $properties['nextCursor'] = $this->nextCursor;
        }

        return array_merge($properties, $this->cache->jsonSerialize());
    }

    public function meta(): array
    {
        return $this->meta;
    }
}
