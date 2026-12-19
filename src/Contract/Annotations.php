<?php

namespace Alcedo\Rml\McpServer\Contract;

/**
 * Interface for value objects that can be exported to their array
 * representation, e.g. for JSON serialization.
 */
interface Annotations
{
    /**
     * @return array
     */
    public function toArray(): array;
}
