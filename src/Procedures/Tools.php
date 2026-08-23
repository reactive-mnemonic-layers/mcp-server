<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Model\Result;
use Alcedo\Rml\McpServer\Repository\ToolRepository;

final readonly class Tools
{
    public function __construct(private ToolRepository $repository)
    {
        // ...
    }

    public function list(string $cursor, array $_meta): Result
    {
        $tools = $this->repository->findList($cursor);

        return Result::fromModel('complete', $tools);
    }
}
