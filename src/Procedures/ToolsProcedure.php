<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\RequireInput;
use Alcedo\Rml\McpServer\Contract\SchemaAwareClass;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Result\Tool\ListToolsResult;
use Alcedo\Rml\McpServer\Result\Tool\Tool;
use Alcedo\Rml\McpServer\Validator\SchemaValidator;

/**
 * MCP procedure group exposing the "tools/*" JSON-RPC methods, currently
 * only "tools/list" used by clients to discover the tools available on
 * the server.
 */
final class ToolsProcedure implements McpProcedure, ServerAware, McpPrimitive
{
    use ServerAwareTrait;

    private readonly SchemaValidator $schemaValidator;

    /**
     * @param ToolsContainer $toolsContainer The repository used to look up tools.
     */
    public function __construct(private readonly ToolsContainer $toolsContainer)
    {
        $this->schemaValidator = new SchemaValidator();
    }

    /**
     * @param array $_meta
     * @param string $cursor An opaque cursor identifying the page of tools to return.
     *
     * @return ListToolsResult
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
        $isToolObject = is_array($tool) && is_object($tool[0]);
        $isSchemaAware = false;
        if ($isToolObject) {
            if ($tool[0] instanceof RequireInput) {
                $tool[0]->setInputResponse($inputResponse);
                $tool[0]->setRequestState($requestState);
            }
            if ($tool[0] instanceof SchemaAwareClass) {
                $isSchemaAware = true;
            }
        }
        if ($isSchemaAware) {
            $inputSchema = $tool[0]->getInputSchema();
            if ($inputSchema) {
                $this->schemaValidator->validateSchema($arguments, $inputSchema);
            }
        }
        // TODO Surround execution in try-catch and control the resultType
        $content = is_callable($tool) ? $tool(...$arguments) : null;
        if ($content instanceof Result) {
            return $content;
        }

        if ($isSchemaAware) {
            $outputSchema = $tool[0]->getOutputSchema();
            if ($outputSchema) {
                $this->schemaValidator->validateSchema($content, $outputSchema);
            }
        }

        return new Tool(
            'complete',
            $this->prepareContent($content),
            meta: $this->getServer()->meta()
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
            'tools/list' => [static::class, 'list'],
            'tools/call' => [static::class, 'call'],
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

    private function prepareContent(mixed $content): ContentBlock
    {
        if ($content instanceof ContentBlock) {
            return $content;
        }

        return new TextContent(is_scalar($content) ? $content : json_encode($content));
    }
}
