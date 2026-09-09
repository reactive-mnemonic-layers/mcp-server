<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Result\Prompt\ListPromptsResult;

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
     * @param PromptsContainer $promptsContainer The repository used to look up prompts.
     */
    public function __construct(private PromptsContainer $promptsContainer)
    {
        // ...
    }

    /**
     * Returns a page of the prompts available on the server.
     *
     * @param array $_meta The request's `_meta` bag.
     * @param string $cursor An opaque cursor identifying the page of prompts to return; empty
     *                       starts from the first page.
     *
     * @return ListPromptsResult The prompts for the requested page.
     */
    public function list(array $_meta, string $cursor = ''): ListPromptsResult
    {
        return new ListPromptsResult(
            'completed',
            $this->promptsContainer->list($cursor)
        );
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
