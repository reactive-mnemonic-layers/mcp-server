<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Model\Result;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Repository\ToolRepository;
use Alcedo\Rml\McpServer\Model\Server;

final class ToolsProcedure implements McpProcedure, ServerAware
{
    use ServerAwareTrait;

    public function __construct(private readonly ToolRepository $repository)
    {
        // ...
    }

    public function list(string $cursor, array $_meta): Result
    {
        $tools = $this->repository->findList($cursor);

        return Result::fromModel('complete', $tools);
    }

    public function getProceduresMap(Server $server): array
    {
        return [
            'tools/list' => [static::class, 'list'],
        ];
    }
}
