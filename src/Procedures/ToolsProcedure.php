<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Result\Tool\ListToolsResult;

/**
 * MCP procedure group exposing the "tools/*" JSON-RPC methods, currently
 * only "tools/list" used by clients to discover the tools available on
 * the server.
 */
final class ToolsProcedure implements McpProcedure, ServerAware, McpPrimitive
{
    use ServerAwareTrait;

    /**
     * @param ToolsContainer $toolsContainer The repository used to look up tools.
     */
    public function __construct(private readonly ToolsContainer $toolsContainer)
    {
        // ...
    }

    /**
     * @param array $_meta
     * @param string $cursor An opaque cursor identifying the page of tools to return.
     *
     * @return ListToolsResult
     *
     * @throws ValidationException
     */
    public function list(array $_meta, string $cursor = ''): ListToolsResult
    {
        if (!$cursor) {
            $cursor = base64_encode('10|1');
        }
        $tools = $this->toolsContainer->list($cursor);
        $nextCursor = $this->nextCursor($cursor);

        return new ListToolsResult('complete', $tools, $nextCursor);
    }

    public function call(
        string $name,
        array $arguments = [],
        string $requestState = '',
        array $inputResponse = [],
        array $_meta = []
    ): Result {
        $tool = $this->toolsContainer->get($name);
        if ($tool) {

        }
        // ...
        return new Result('complete', []);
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

    /**
     * Computes and returns the next cursor based on the provided previous cursor.
     *
     * @param string $prevCursor The cursor value to determine the next position.
     *
     * @return string The calculated next cursor.
     */
    public function nextCursor(string $prevCursor): string
    {
        $decoded = base64_decode($prevCursor);
        $parts = explode('|', $decoded);
        $parts[1]++;

        return base64_encode(implode('|', $parts));
    }
}
