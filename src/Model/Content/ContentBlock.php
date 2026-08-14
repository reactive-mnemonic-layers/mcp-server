<?php

namespace Alcedo\Rml\McpServer\Model\Content;

use JsonSerializable;

/**
 * A piece of content exchanged as part of a prompt message or a tool call
 * result, as defined by the MCP specification.
 */
interface ContentBlock extends JsonSerializable
{
    /**
     * The MCP content type discriminator, e.g. "text", "image", "audio",
     * "resource" or "resource_link".
     *
     * @return string
     */
    public function type(): string;
}
