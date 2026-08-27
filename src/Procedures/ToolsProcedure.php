<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Model\Result;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Repository\ToolRepository;
use Alcedo\Rml\McpServer\Model\Server;

/**
 * MCP procedure group exposing the "tools/*" JSON-RPC methods, currently
 * only "tools/list" used by clients to discover the tools available on
 * the server.
 */
final class ToolsProcedure implements McpProcedure, ServerAware, McpPrimitive
{
    use ServerAwareTrait;

    /**
     * @param ToolRepository $repository The repository used to look up tools.
     */
    public function __construct(private readonly ToolRepository $repository)
    {
        // ...
    }

    /**
     * @param string $cursor An opaque cursor identifying the page of tools to return.
     * @param array $_meta
     *
     * @return Result
     */
    public function list(string $cursor, array $_meta): Result
    {
        $tools = $this->repository->findList($cursor);

        return Result::fromModel('complete', $tools);
    }

    /**
     * @param Server $server The server the procedures are being registered for.
     *
     * @return array
     */
    public function getProceduresMap(Server $server): array
    {
        return [
            'tools/list' => [static::class, 'list'],
        ];
    }

    public function name(): string
    {
        return 'tools';
    }

    public function capabilities(): array
    {
        return [
            'listChanged' => true,
        ];
    }
}
