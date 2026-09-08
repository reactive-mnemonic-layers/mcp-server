<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rmk\McpServer\Contract\ProvideMeta;
use Alcedo\Rmk\McpServer\Contract\RequireMeta;
use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\RequireInput;
use Alcedo\Rml\McpServer\Contract\SchemaAwareClass;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Result\Tool\ListToolsResult;
use Alcedo\Rml\McpServer\Result\Tool\Tool;
use Alcedo\Rml\McpServer\Validator\SchemaValidator;
use Error;
use Exception;
use Psr\Container\ContainerExceptionInterface;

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

    /**
     * Executes a tool
     *
     * @param string $name The tool name to execute.
     * @param array $arguments Arguments for the tool execution.
     * @param string $requestState Request state if multi-round-trip request is used
     * @param array $inputResponse The additional input for multi-round-trip
     * @param array $_meta Meta data
     *
     * @return Result
     *
     * @throws ErrorException
     */
    public function call(
        string $name,
        array $arguments = [],
        string $requestState = '',
        array $inputResponse = [],
        array $_meta = []
    ): Result {
        $meta = $this->getServer()->meta();
        try {
            $tool = $this->toolsContainer->get($name);
            $toolInfo = $this->preToolExecution($tool, $arguments, $inputResponse, $requestState, $_meta);
            $content = is_callable($tool) ? $tool(...$arguments) : $tool;
            if ($content instanceof Result) {
                return $content;
            }
            $preparedContent = $this->prepareContent($content);
            $isStructuredContent = is_array($content) || (is_object($content) && !($content instanceof ContentBlock));
            $this->postToolExecution($tool, $isStructuredContent ? $content : $preparedContent, $toolInfo, $meta);

            return new Tool('complete', $preparedContent, $isStructuredContent ? $content : null, false, $meta);
        } catch (ValidationException $exception) {
            throw ErrorException::fromErrorCode(ErrorCodes::INVALID_PARAMS, $exception, [
                'tool' => $name,
                'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE),
                'validation_message' => $exception->getMessage(),
            ]);
        } catch (Error $exception) {
            throw ErrorException::fromErrorCode(ErrorCodes::INTERNAL_ERROR, $exception, [
                'message' => $exception->getMessage(),
                'code' => $exception->getCode(),
            ]);
        } catch (ContainerExceptionInterface $exception) {
            throw ErrorException::fromErrorCode(ErrorCodes::METHOD_NOT_FOUND, $exception, [
                'tool' => $name,
                'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (Exception $exception) {
            return new Tool(
                'complete',
                $this->prepareContent($exception->getMessage()),
                isError: true,
                meta: $meta
            );
        }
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

    private function preToolExecution(
        mixed $tool,
        array $arguments,
        array $inputResponse,
        string $requestState,
        array $_meta
    ): array {
        $isMetaProvider = false;
        $isSchemaAware = false;
        $theTool = $this->getToolObject($tool);
        if ($theTool) {
            $isMetaProvider = $theTool instanceof ProvideMeta;
            if ($theTool instanceof RequireInput) {
                $theTool->setInputResponse($inputResponse);
                $theTool->setRequestState($requestState);
            }

            $isSchemaAware = $theTool instanceof SchemaAwareClass;

            if ($theTool instanceof RequireMeta) {
                $theTool->setMeta($_meta);
            }
        }
        if ($theTool && $isSchemaAware) {
            $inputSchema = call_user_func([get_class($theTool), 'getInputSchema']);
            $this->schemaValidator->validateSchema($arguments, $inputSchema);
        }

        return [
            'isMetaProvider' => $isMetaProvider,
            'isSchemaAware' => $isSchemaAware,
        ];
    }

    private function postToolExecution(mixed $tool, mixed $content, array $toolInfo, array &$meta): void
    {
        $theTool = $this->getToolObject($tool);
        if ($theTool && $toolInfo['isSchemaAware']) {
            $outputSchema = call_user_func([get_class($theTool), 'getOutputSchema']);
            $this->schemaValidator->validateSchema($content, $outputSchema);
        }

        if ($theTool && $toolInfo['isMetaProvider']) {
            $meta += $theTool->getMeta();
        }
    }

    private function getToolObject(mixed $tool): ?object
    {
        if (is_object($tool)) {
            return $tool;
        } else if (is_array($tool) && is_object($tool[0])) {
            return $tool[0];
        }

        return null;
    }
}
