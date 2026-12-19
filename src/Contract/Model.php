<?php

namespace Alcedo\Rml\McpServer\Contract;

/**
 * Interface for models
 */
interface Model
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
