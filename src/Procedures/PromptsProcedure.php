<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Repository\PromptContainer;

/**
 * MCP procedure group exposing the "prompts/*" JSON-RPC methods, currently
 * only "prompts/list" used by clients to discover the prompts available on
 * the server.
 */
readonly class PromptsProcedure implements McpProcedure, McpPrimitive
{
    /**
     * Constructor method.
     *
     * @param PromptContainer $repository The repository used to look up prompts.
     */
    public function __construct(private PromptContainer $repository)
    {
        // ...
    }

    /**
     * @param string $cursor An opaque cursor identifying the page of prompts to return.
     *
     * @return array The prompts for the requested page.
     */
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

    /**
     * @return string The primitive name under which the capabilities are advertised.
     */
    public function name(): string
    {
        return 'prompts';
    }

    /**
     * @return array The capability flags advertised for the prompts primitive.
     */
    public function capabilities(): array
    {
        return [
            'listChanged' => true,
        ];
    }
}
