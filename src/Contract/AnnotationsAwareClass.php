<?php

namespace Alcedo\Rml\McpServer\Contract;

/**
 * Interface for classes that can expose MCP annotations describing how
 * they should be used.
 */
interface AnnotationsAwareClass
{
    /**
     * @return Annotations|null
     */
    public static function getAnnotations(): ?Annotations;
}
