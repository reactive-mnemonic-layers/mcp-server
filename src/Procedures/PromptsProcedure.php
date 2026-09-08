<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Repository\PromptContainer;

/**
 * MCP procedure group exposing the "prompts/*" JSON-RPC methods. Currently, it
 * exposes no procedures.
 */
readonly class PromptsProcedure implements McpProcedure, McpPrimitive
{
    public function __construct(private PromptContainer $repository)
    {
        // ...
    }

    public function list(string $cursor = ''): array
    {
        return $this->repository->list($cursor);
    }

    /**
     * @param Server $server The server the procedures are being registered for.
     *
     * @return array
     */
    public function getProceduresMap(Server $server): array
    {
        return [
            'prompts/list' => [static::class, 'list'],
        ];
    }

    public function name(): string
    {
        return 'prompts';
    }

    public function capabilities(): array
    {
        return [
            'listChanged' => true,
        ];
    }
}
