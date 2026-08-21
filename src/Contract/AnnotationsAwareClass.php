<?php

namespace Alcedo\Rml\McpServer\Contract;

interface AnnotationsAwareClass
{
    public static function getAnnotations(): ?Annotations;
}
