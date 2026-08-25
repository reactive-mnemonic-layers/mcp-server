<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\Contract\Contract\ServerAware;
use Alcedo\Rml\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Model\Result;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Repository\ToolRepository;
use Alcedo\Rml\McpServer\Server;

final readonly class ToolsProcedure implements McpProcedure, ServerAware
{
    use ServerAwareTrait;

    public function __construct(private ToolRepository $repository)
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
            'tools/list' => [$this, 'list'],
        ];
    }
}
