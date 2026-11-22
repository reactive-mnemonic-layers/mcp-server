<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Result\Resource\ListResourceResult;
use Alcedo\Rml\McpServer\Result\Resource\ListResourceTemplatesResult;
use Alcedo\Rml\McpServer\Result\Resource\ReadResourceResult;
use Alcedo\Rml\McpServer\Result\Result;

/**
 * MCP procedure group exposing the "resources/*" JSON-RPC methods: "resources/list"
 * used by clients to discover the resources available on the server, "resources/read"
 * used to read the contents of one of them, and "resources/templates/list" used to
 * discover the uri templates the server exposes resources under.
 */
class ResourcesProcedure implements McpProcedure, ServerAware, McpPrimitive
{
    use ServerAwareTrait;

    /**
     * Constructor method.
     *
     * @param ResourcesContainer $resourcesContainer The repository used to look up resources.
     */
    public function __construct(private readonly ResourcesContainer $resourcesContainer)
    {
        // ...
    }

    /**
     * Returns a page of the resources available on the server.
     *
     * @param array $_meta The request's `_meta` bag.
     * @param string $cursor An opaque cursor identifying the page of resources to return; empty
     *                       starts from the first page.
     *
     * @return ListResourceResult The resources for the requested page.
     */
    public function list(array $_meta, string $cursor = ''): ListResourceResult
    {
        return new ListResourceResult(
            'complete',
            $this->resourcesContainer->list($cursor)
        );
    }

    /**
     * Returns a page of the resource templates available on the server.
     *
     * @param array $_meta The request's `_meta` bag.
     * @param string $cursor An opaque cursor identifying the page of resource templates to
     *                       return; empty starts from the first page.
     *
     * @return ListResourceTemplatesResult The resource templates for the requested page.
     */
    public function listTemplates(array $_meta, string $cursor = ''): ListResourceTemplatesResult
    {
        return new ListResourceTemplatesResult(
            'complete',
            $this->resourcesContainer->listTemplates($cursor)
        );
    }

    /**
     * Reads the contents of a resource identified by its uri.
     *
     * @param string $uri The uri of the resource to read.
     * @param array $_meta The request's `_meta` bag.
     *
     * @return Result
     *
     * @throws ErrorException
     */
    public function read(string $uri, array $_meta = []): Result
    {
        $meta = $this->getServer()->meta();
        try {
            $contents = $this->resourcesContainer->read($uri);

            return new ReadResourceResult('complete', $contents, $meta);
        } catch (ValidationException $exception) {
            throw ErrorException::fromErrorCode(ErrorCodes::INVALID_PARAMS, $exception, [
                'uri' => $uri,
                'validation_message' => $exception->getMessage(),
            ]);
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
            'resources/list' => [static::class, 'list'],
            'resources/read' => [static::class, 'read'],
            'resources/templates/list' => [static::class, 'listTemplates'],
        ];
    }

    /**
     * @return string The primitive name under which the capabilities are advertised.
     */
    public function name(): string
    {
        return 'resources';
    }

    /**
     * @return array The capability flags advertised for the resources primitive. Empty: see
     *               {@see \Alcedo\Rml\McpServer\Procedures\ToolsProcedure::capabilities()}.
     */
    public function capabilities(): array
    {
        return [];
    }
}
