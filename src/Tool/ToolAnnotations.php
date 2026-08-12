<?php

namespace Alcedo\Rml\McpServer\Tool;

use JsonSerializable;

/**
 * Additional, non-authoritative hints describing a tool's behavior, as
 * defined by the MCP specification.
 */
readonly class ToolAnnotations implements JsonSerializable
{
    public function __construct(
        private ?string $title = null,
        private ?bool $readOnlyHint = null,
        private ?bool $destructiveHint = null,
        private ?bool $idempotentHint = null,
        private ?bool $openWorldHint = null
    ) {
        // ...
    }

    public function jsonSerialize(): array
    {
        $return = [];
        if ($this->title !== null) {
            $return['title'] = $this->title;
        }
        if ($this->readOnlyHint !== null) {
            $return['readOnlyHint'] = $this->readOnlyHint;
        }
        if ($this->destructiveHint !== null) {
            $return['destructiveHint'] = $this->destructiveHint;
        }
        if ($this->idempotentHint !== null) {
            $return['idempotentHint'] = $this->idempotentHint;
        }
        if ($this->openWorldHint !== null) {
            $return['openWorldHint'] = $this->openWorldHint;
        }

        return $return;
    }
}
