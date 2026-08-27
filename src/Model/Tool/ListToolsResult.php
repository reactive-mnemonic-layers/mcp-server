<?php

namespace Alcedo\Rml\McpServer\Model\Tool;

use Alcedo\Rml\McpServer\Contract\Model;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\CacheTrait;
use Alcedo\Rml\McpServer\Model\Result;
use JsonSerializable;

/**
 * The result returned by the server for a tools/list request, as defined
 * by the MCP specification.
 *
 * The constructor validates that every tool is a Tool instance.
 */
class ListToolsResult extends Result implements Model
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
     *
     * @throws ValidationException If a tool is not a Tool instance.
     */
    public function __construct(
        string $resultType,
        private array $tools,
        private ?string $nextCursor = null,
        protected readonly int $ttlMs = 0,
        protected readonly string $cacheScope = 'public',
        private array $meta = []
    ) {
        $this->validateTools($this->tools);

        parent::__construct($resultType, $this->properties(), $this->meta());
    }

    /**
     * The tools available on the server.
     *
     * @return Tool[]
     */
    public function tools(): array
    {
        return $this->tools;
    }

    /**
     * The pagination cursor for the result following this one, if any.
     *
     * @return string|null
     */
    public function nextCursor(): ?string
    {
        return $this->nextCursor;
    }

    public function properties(): array
    {
        $properties = [
            'tools' => $this->tools,
            'ttlMs' => $this->ttlMs(),
            'cacheScope' => $this->cacheScope(),
        ];
        if ($this->nextCursor !== null) {
            $properties['nextCursor'] = $this->nextCursor;
        }

        return $properties;
    }

    public function meta(): array
    {
        return $this->meta;
    }

    /**
     * Validates that every tool is a Tool instance.
     *
     * @param Tool[] $tools The tools to validate.
     *
     * @return void
     *
     * @throws ValidationException If a tool is not a Tool instance.
     */
    private function validateTools(array $tools): void
    {
        foreach ($tools as $tool) {
            if (!$tool instanceof Tool) {
                throw new ValidationException('Every tool must be an instance of ' . Tool::class);
            }
        }
    }
}
