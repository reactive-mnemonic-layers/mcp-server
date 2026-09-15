<?php

namespace Alcedo\Rml\McpServer\Contract;

/**
 * Interface for a tool that needs the request's `_meta` bag handed to it
 * before execution, as defined by the MCP specification.
 */
interface RequireMeta
{
    /**
     * @param array $meta The `_meta` entries sent with the request.
     *
     * @return void
     */
    public function setMeta(array $meta): void;
}
