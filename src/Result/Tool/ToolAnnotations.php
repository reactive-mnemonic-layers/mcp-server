<?php

namespace Alcedo\Rml\McpServer\Result\Tool;

use Alcedo\Rml\McpServer\Contract\Annotations;
use JsonSerializable;

/**
 * Additional, non-authoritative hints describing a tool's behavior, as
 * defined by the MCP specification.
 */
readonly class ToolAnnotations implements Annotations, JsonSerializable
{
    /**
     * Constructor method.
     *
     * @param string|null $title A human-readable display name for the tool.
     * @param bool|null $readOnlyHint Whether the tool does not modify its environment.
     * @param bool|null $destructiveHint Whether the tool may perform destructive updates.
     * @param bool|null $idempotentHint Whether repeated calls with the same arguments have no
     *                                  additional effect.
     * @param bool|null $openWorldHint Whether the tool interacts with an open world of external
     *                                 entities, as opposed to a closed, well-known set.
     */
    public function __construct(
        private ?string $title = null,
        private ?bool $readOnlyHint = null,
        private ?bool $destructiveHint = null,
        private ?bool $idempotentHint = null,
        private ?bool $openWorldHint = null
    ) {
        // ...
    }

    /**
     * Serializes the annotations into their MCP wire representation, omitting unset fields.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @return array The set hints as an associative array, omitting unset ones.
     */
    public function toArray(): array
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
