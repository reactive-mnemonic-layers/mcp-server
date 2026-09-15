<?php

namespace Alcedo\Rml\McpServer\Model\Content;

use Alcedo\Rml\McpServer\Model\Annotations;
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

    /**
     * The content's payload as a plain associative array, used to validate
     * the block against a tool's output JSON Schema. Unlike jsonSerialize(),
     * this omits the "type" discriminator and any presentational metadata,
     * exposing only the values a schema is expected to describe.
     *
     * @return array
     */
    public function outputParameters(): array;

    /**
     * Constructs a new instance of the class using the provided message template, arguments,
     * and optional annotations.
     *
     * @param string $messageTemplate The template string for the message, containing placeholders for arguments.
     * @param array $arguments An array of arguments to replace placeholders in the message template.
     * @param Annotations|null $annotations Optional annotations to provide additional context or metadata.
     *
     * @return self
     */
    public static function build(string $messageTemplate, array $arguments, ?Annotations $annotations = null): self;
}
