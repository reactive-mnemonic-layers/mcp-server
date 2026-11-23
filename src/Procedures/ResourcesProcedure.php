<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\ProvideMeta;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\MultiRoundTripWiringTrait;
use Alcedo\Rml\McpServer\Model\ReservedMetaTrait;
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
    use MultiRoundTripWiringTrait;
    use ReservedMetaTrait;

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
     * Reads the contents of a resource identified by its uri, wiring the request
     * state, input responses, and `_meta` into the resources container when it
     * takes part in an MCP multi-round-trip exchange. The container's own
     * contributed `_meta` is merged in afterward, with the `com.alcedo-rml/`
     * namespace this package reserves for its own `_meta` extensions stripped
     * first — see {@see ReservedMetaTrait}. That protection does NOT reach a
     * container that returns its own {@see Result} directly (the `instanceof
     * Result` check below): that path bypasses $meta entirely by design, the same
     * way it already bypasses the `ProvideMeta` merge, so such a container could
     * still embed a forged entry under this namespace in its own Result if it
     * chose to.
     *
     * @param string $uri The uri of the resource to read.
     * @param string $requestState Request state if a multi-round-trip request is used.
     * @param array $inputResponses The client's answers to a previous round of input requests.
     * @param array $_meta The request's `_meta` bag.
     *
     * @return Result
     *
     * @throws ErrorException
     */
    public function read(
        string $uri,
        string $requestState = '',
        array $inputResponses = [],
        array $_meta = []
    ): Result {
        $meta = $this->getServer()->meta();
        try {
            $this->wireMultiRoundTripRequest($this->resourcesContainer, $inputResponses, $requestState, $_meta);

            $contents = $this->resourcesContainer->read($uri);
            if ($contents instanceof Result) {
                return $contents;
            }

            if ($this->resourcesContainer instanceof ProvideMeta) {
                $meta += $this->withoutReservedMetaKeys($this->resourcesContainer->getMeta());
            }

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
