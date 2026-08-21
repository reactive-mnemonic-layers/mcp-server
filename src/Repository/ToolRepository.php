<?php

namespace Alcedo\Rml\McpServer\Repository;

use Alcedo\Rml\McpServer\Model\Tool\ListToolsResult;
use Alcedo\Rml\McpServer\Model\Tool\Tool;

interface ToolRepository
{
    public function findList(string $cursor): ListToolsResult;

    public function findByName(string $name): ?Tool;
}
