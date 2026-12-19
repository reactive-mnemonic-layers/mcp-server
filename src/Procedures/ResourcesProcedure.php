<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\ProvideCacheHints;
use Alcedo\Rml\McpServer\Contract\ProvideMeta;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Exception\DeliberateErrorException;
use Alcedo\Rml\McpServer\Exception\InvalidInputRequestsException;
use Alcedo\Rml\McpServer\Exception\ResourceNotFoundException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\McpErrorCodes;
use Alcedo\Rml\McpServer\Model\MultiRoundTripWiringTrait;
use Alcedo\Rml\McpServer\Model\ReservedMetaTrait;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Result\Resource\ListResourceResult;
use Alcedo\Rml\McpServer\Result\Resource\ListResourceTemplatesResult;
use Alcedo\Rml\McpServer\Result\Resource\ReadResourceResult;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Utility\Cache;
use Psr\Log\LoggerInterface;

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
    use SanitizesCalledCodeErrorsTrait;
    use ChecksInputRequestsTrait;

    /**
     * Constructor method.
     *
     * @param ResourcesContainer $resourcesContainer The repository used to look up resources.
     * @param LoggerInterface|null $logger Receives failures of the container whose details
     *                                     are withheld from the client. Without one they are
     *                                     not recorded (a client can trigger them at will).
     */
    public function __construct(
        private readonly ResourcesContainer $resourcesContainer,
        private readonly ?LoggerInterface $logger = null
    )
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
     * @return ListResourceResult The resources for the requested page, with the caching
     *                            hints of a {@see ProvideCacheHints} container.
     *
     * @throws ErrorException If the container or its caching hints fail; only the error
     *                        code of what the container raised reaches the client.
     */
    public function list(array $_meta, string $cursor = ''): ListResourceResult
    {
        $resources = $this->listFromCalledCode(
            fn (): array => $this->resourcesContainer->list($cursor),
            'Resources container',
            ['cursor' => $cursor]
        );
        $cache = $this->cacheHintsFor('resources/list', ['cursor' => $cursor]);

        return new ListResourceResult(
            'complete',
            $resources,
            ttlMs: $cache?->ttlMs ?? 0,
            cacheScope: $cache?->scope ?? 'public'
        );
    }

    /**
     * Returns a page of the resource templates available on the server.
     *
     * @param array $_meta The request's `_meta` bag.
     * @param string $cursor An opaque cursor identifying the page of resource templates to
     *                       return; empty starts from the first page.
     *
     * @return ListResourceTemplatesResult The resource templates for the requested page, with
     *                                     the caching hints of a {@see ProvideCacheHints} container.
     *
     * @throws ErrorException If the container or its caching hints fail; only the error
     *                        code of what the container raised reaches the client.
     */
    public function listTemplates(array $_meta, string $cursor = ''): ListResourceTemplatesResult
    {
        $templates = $this->listFromCalledCode(
            fn (): array => $this->resourcesContainer->listTemplates($cursor),
            'Resources container',
            ['cursor' => $cursor]
        );
        $cache = $this->cacheHintsFor('resources/templates/list', ['cursor' => $cursor]);

        return new ListResourceTemplatesResult(
            'complete',
            $templates,
            ttlMs: $cache?->ttlMs ?? 0,
            cacheScope: $cache?->scope ?? 'public'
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
     * The result's caching hints come from a {@see ProvideCacheHints} container,
     * asked only once the contents were read: not when the read fails, and not for
     * a Result the container returns itself, which keeps its own hints.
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
            if (!$contents instanceof Result && $this->resourcesContainer instanceof ProvideMeta) {
                $this->mergeProvidedMeta($meta, $this->resourcesContainer->getMeta());
            }
        } catch (ErrorException $exception) {
            // Raised by the container (or one of its hooks), not composed here: only its
            // code reaches the client.
            throw $this->translateContainerError($exception, ['uri' => $uri]);
        } catch (InvalidInputRequestsException $exception) {
            $this->logCalledCodeFailure('error', 'Called code returned invalid input requests', ['uri' => $uri], $exception);
            throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, ['uri' => $uri]);
        } catch (ValidationException $exception) {
            // This package validates no client input here: the container rejected the
            // request (e.g. an unknown URI) or failed validating its own data (e.g. a
            // model built from a stored, internal URI). Still INVALID_PARAMS, but its
            // message may carry an internal value, so it is withheld and logged.
            $this->logCalledCodeFailure('info', 'Resource container rejected the request', ['uri' => $uri], $exception);
            throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, ['uri' => $uri]);
        }

        if ($contents instanceof Result) {
            // Outside the container's try, which would replace the data of the error.
            $this->assertClientSupportsInputRequests($contents, $_meta, ['uri' => $uri]);

            return $contents;
        }

        // Outside the container's try, like the result below: a failure of the hints is
        // the container's fault, not the client's invalid params.
        $cache = $this->cacheHintsFor('resources/read', ['uri' => $uri]);

        // Outside the container's try: entries that are not resource contents are the
        // container's fault (INTERNAL_ERROR), not the client's invalid params.
        return $this->buildResultFromCalledCode(
            fn (): ReadResourceResult => new ReadResourceResult(
                'complete',
                $contents,
                ttlMs: $cache?->ttlMs ?? 0,
                cacheScope: $cache?->scope ?? 'public',
                meta: $meta
            ),
            ['uri' => $uri]
        );
    }

    /**
     * Logs and sanitizes an ErrorException the container raised. A missing resource keeps
     * the message the MCP specification defines for it.
     *
     * @param ErrorException $exception The error raised by the container.
     * @param array $params The request parameters, also the client-visible error data.
     *
     * @return ErrorException The error for the client.
     */
    private function translateContainerError(ErrorException $exception, array $params): ErrorException
    {
        $isNotFound = $exception instanceof ResourceNotFoundException
            || $exception->getCode() === McpErrorCodes::LEGACY_RESOURCE_NOT_FOUND;
        // A not-found read is client-triggerable at will: info, not warning.
        $this->logCalledCodeProtocolError(
            $isNotFound ? 'info' : 'warning',
            'Resource container raised a protocol error',
            $params,
            $exception
        );

        return $isNotFound
            ? DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, $params, 'Resource not found')
            : $this->sanitizeCalledCodeError($exception, $params);
    }

    /**
     * Asks a {@see ProvideCacheHints} container for the caching hints of a result. The
     * hints are the server's own decision, never the client's input, so any failure of
     * the hook is a server-side fault: a ValidationException (e.g. the container built
     * an invalid {@see Cache}) becomes INTERNAL_ERROR, logged at error, and an
     * ErrorException keeps only its code, as for the container's other methods.
     *
     * @param string $method The MCP method whose result is being built.
     * @param array $params The request parameters identifying the response, also the
     *                      client-visible error data.
     *
     * @return Cache|null The container's hints, or null when it provides none.
     *
     * @throws ErrorException If the hook fails.
     */
    private function cacheHintsFor(string $method, array $params): ?Cache
    {
        if (!$this->resourcesContainer instanceof ProvideCacheHints) {
            return null;
        }

        try {
            return $this->resourcesContainer->getCacheHints($method, $params);
        } catch (ValidationException $exception) {
            $this->logCalledCodeFailure('error', 'Resource container returned invalid cache hints', $params, $exception);
            throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, $params);
        } catch (ErrorException $exception) {
            throw $this->translateContainerError($exception, $params);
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
