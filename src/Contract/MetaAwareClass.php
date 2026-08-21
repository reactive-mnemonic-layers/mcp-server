<?php

namespace Alcedo\Rml\McpServer\Contract;

interface MetaAwareClass
{
    public static function getMeta(): array;
}
