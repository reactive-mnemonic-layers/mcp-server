<?php

namespace Alcedo\Rml\McpServer\Model;

/**
 * Interface for models
 */
interface ModelInterface
{
    /**
     * @return array
     */
    public function properties(): array;

    /**
     * @return array
     */
    public function meta(): array;
}
