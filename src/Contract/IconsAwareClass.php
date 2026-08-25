<?php

namespace Alcedo\Rml\McpServer\Contract;

/**
 * Interface for classes that can expose the icons representing them.
 */
interface IconsAwareClass
{
    /**
     * @return \Alcedo\Rml\McpServer\Model\Icon[]
     */
    public static function getIcons(): array;
}
