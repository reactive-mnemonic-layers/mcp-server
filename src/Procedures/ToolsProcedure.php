<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\ProvideMeta;
use Alcedo\Rml\McpServer\Contract\SchemaAwareClass;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\McpErrorCodes;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
use Alcedo\Rml\McpServer\Model\MultiRoundTripWiringTrait;
use Alcedo\Rml\McpServer\Model\ResolvesPrimitiveObjectTrait;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;
use Alcedo\Rml\McpServer\RateLimit\RateLimitGuard;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Result\Tool\ListToolsResult;
use Alcedo\Rml\McpServer\Result\Tool\Tool;
use Alcedo\Rml\McpServer\Validator\SchemaValidator;
use Error;
use Exception;
use Psr\Container\ContainerExceptionInterface;

/**
 * MCP procedure group exposing the "tools/*" JSON-RPC methods: "tools/list"
 * used by clients to discover the tools available on the server, and
 * "tools/call" used to execute one of them.
 */
final class ToolsProcedure implements McpProcedure, ServerAware, McpPrimitive
{
    use ServerAwareTrait;
    use ResolvesPrimitiveObjectTrait;
    use MultiRoundTripWiringTrait;

    /**
     * @var SchemaValidator Validates tool arguments and results against their declared schemas.
     */
    private readonly SchemaValidator $schemaValidator;

    /**
     * @param ToolsContainer $toolsContainer The repository used to look up tools.
     * @param RateLimitGuard|null $rateLimitGuard Enforces a rate limit on "tools/call", by
     *                                              the precedence {@see RateLimitGuard::check()}
     *                                              documents. Null (the default) disables rate
     *                                              limiting entirely, with zero overhead.
     */
    public function __construct(
        private readonly ToolsContainer $toolsContainer,
        private readonly ?RateLimitGuard $rateLimitGuard = null
    ) {
        $this->schemaValidator = new SchemaValidator();
    }

    /**
     * Returns a page of the tools available on the server.
     *
     * @param array $_meta The request's `_meta` bag.
     * @param string $cursor An opaque cursor identifying the page of tools to return; empty
     *                       starts from the first page.
     *
     * @return ListToolsResult The page of tools and the cursor pointing at the next page.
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
     * Executes a tool. When a {@see RateLimitGuard} is configured, every call is counted
     * against the limit, including a multi-round-trip continuation: the client-supplied
     * $requestState is unauthenticated input (this package has no way to verify it
     * corresponds to a real, previously-paused call for this tool), so exempting a
     * non-empty $requestState from the check would let any caller bypass the limit at
     * will simply by sending a made-up one.
     *
     * @param string $name The tool name to execute.
     * @param array $arguments Arguments for the tool execution.
     * @param string $requestState Request state if multi-round-trip request is used
     * @param array $inputResponses The client's answers to a previous round of input requests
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
        array $inputResponses = [],
        array $_meta = []
    ): Result {
        $meta = $this->getServer()->meta();
        try {
            try {
                $tool = $this->toolsContainer->get($name);
            } catch (\Throwable $exception) {
                // Resolution failed; still enforced (not skipped outright), since
                // repeatedly triggering a resolution failure is itself a cheap way to
                // spam the server if left completely uncounted -- but WHICH bucket
                // depends on whether $name itself can be trusted as a verified identity.
                // has() is PSR-11's own, authoritative answer to exactly that question
                // (the spec guarantees has($id) === true iff get($id) will not throw a
                // NotFoundExceptionInterface), so it is asked directly here rather than
                // inferred by sniffing which exception type get() happened to throw --
                // which cannot, even in principle, tell apart "$name itself was never
                // registered" from "a registered tool's own transitive dependency wasn't
                // found," since real containers (Symfony DependencyInjection, PHP-DI)
                // throw the same NotFoundExceptionInterface for both.
                //
                // Either way there is no constructed object to check ProvideRateLimit or
                // the #[RateLimit] attribute against, so only a server default can apply;
                // when $name is NOT a verified identity it is never keyed by $name itself
                // (see RateLimitContext::forUnknownTool()), so probing with made-up names
                // cannot be used to bypass that default.
                //
                // Guarded by $this->rateLimitGuard !== null here, not left to
                // enforceRateLimit()'s own (otherwise sufficient) check: has() is an
                // argument expression, evaluated before enforceRateLimit() runs at all,
                // so skipping the call itself is the only way to keep this path truly
                // free when no guard is configured. has() is also PSR-11 API the
                // container implements, not internal state this package controls, so a
                // non-conforming implementation could throw from it just as one could
                // from get() -- wrapped separately so a broken has() can never replace
                // $exception (the real resolution failure) with itself, nor skip
                // enforceRateLimit() outright; it just falls back to the same
                // conservative "unverified" treatment a non-conforming get() already gets.
                if ($this->rateLimitGuard !== null) {
                    try {
                        $toolExists = $this->toolsContainer->has($name);
                    } catch (\Throwable) {
                        $toolExists = false;
                    }

                    $this->enforceRateLimit(null, $toolExists, $name, $arguments, $_meta, $meta);
                }

                throw $exception;
            }
            $this->enforceRateLimit($tool, true, $name, $arguments, $_meta, $meta);
            $toolInfo = $this->preToolExecution($tool, $arguments, $inputResponses, $requestState, $_meta);
            $content = is_callable($tool) ? $tool(...$arguments) : $tool;
            if ($content instanceof Result) {
                // Returned exactly as the tool built it, deliberately without merging
                // $meta (which may by now carry rate-limit bookkeeping from
                // enforceRateLimit() above, consumed correctly regardless) into it:
                // a tool/container that returns its own Result already takes full
                // control of the response shape, the same way it already bypasses
                // ProvideMeta's merge via this exact pattern elsewhere in this
                // codebase (e.g. ResourcesProcedure::read()). The rate limit is still
                // enforced correctly either way; only the informational _meta
                // surfacing of the remaining allowance is unavailable on this path.
                return $content;
            }
            $preparedContent = $this->prepareContent($content);
            $isStructuredContent = is_array($content) || (is_object($content) && !($content instanceof ContentBlock));
            $this->postToolExecution($tool, $isStructuredContent ? $content : $preparedContent, $toolInfo, $meta);

            return new Tool('complete', [$preparedContent], $isStructuredContent ? $content : null, false, $meta);
        } catch (ErrorException $exception) {
            // Already a well-formed protocol error -- not just the rate-limit denial
            // or INTERNAL_ERROR this method's own code can throw, but also one a tool
            // callable itself throws directly to signal a specific JSON-RPC error.
            // Rethrown as-is rather than falling into the catch-all Exception branch
            // below, which would otherwise mask its code/data behind a soft
            // isError: true tool result instead of propagating it as the real
            // protocol error it already is.
            throw $exception;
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
                [$this->prepareContent($exception->getMessage())],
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

    /**
     * @return string The primitive name under which the capabilities are advertised.
     */
    public function name(): string
    {
        return 'tools';
    }

    /**
     * @return array The capability flags advertised for the tools primitive. Empty: this
     *               package has no live notification delivery yet (see {@see
     *               \Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure}), so
     *               `listChanged` is not advertised until a client calling
     *               "subscriptions/listen" can actually expect live updates rather than
     *               this package's current synchronous polling approximation.
     */
    public function capabilities(): array
    {
        return [];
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

    /**
     * Resolves and enforces the effective rate limit for this call via the configured
     * {@see RateLimitGuard}, throwing when denied, and otherwise merging the remaining
     * allowance into $meta so a successful result can surface it, under the
     * non-reserved `com.alcedo-rml/rateLimit` key (the same convention
     * {@see \Alcedo\Rml\McpServer\Result\SubscriptionsListenResult} uses) rather than
     * a bare `rateLimit`. A {@see ProvideMeta} tool cannot forge that key: this call
     * merges it into $meta before {@see self::postToolExecution()} ever runs, and that
     * method strips the whole `com.alcedo-rml/` namespace from whatever a tool
     * contributes before merging it in -- not just this key, and not only when it
     * happens to already be set (`$meta += ...` would otherwise let an *unset* key,
     * e.g. when this call resolves no applicable config at all, through untouched).
     *
     * Anything thrown while resolving or enforcing the limit — a {@see ValidationException}
     * from a misconfigured `#[RateLimit]` attribute (e.g. a non-positive limit), or any
     * other exception a {@see \Alcedo\Rml\McpServer\Contract\RateLimiterStore} or a
     * {@see \Alcedo\Rml\McpServer\Contract\SelfRateLimited} tool raises (e.g. a store's
     * connection failure) — is a server-side problem, not one with this call's
     * arguments, so it is reported as `INTERNAL_ERROR` here rather than reaching
     * {@see self::call()}'s own catch chain, which would otherwise either misreport
     * it to the client as `INVALID_PARAMS` (its `ValidationException` catch) or mask
     * it as a soft `isError: true` tool result carrying the raw exception message
     * (its catch-all `Exception` branch) instead of a proper protocol error.
     *
     * A no-op when no {@see RateLimitGuard} is configured, so every call site can
     * call this unconditionally rather than repeating the null check itself.
     *
     * @param mixed $tool The tool resolved from the container (an object or a [$object, $method]
     *                     pair), or null when the call names a tool that does not exist (only the
     *                     server default, if any, can still apply).
     * @param bool $toolExists Whether $name resolved to a real, registered tool. Threaded into
     *                          the built {@see RateLimitContext} via {@see RateLimitContext::forUnknownTool()}
     *                          when false, since a key resolver must know not to key or scope by
     *                          $name in that case (see that method's docblock).
     * @param string $name The tool name being called.
     * @param array $arguments The arguments the tool is being called with.
     * @param array $_meta The request's `_meta` bag.
     * @param array $meta The result's `_meta` bag, updated in place on an allowed call.
     *
     * @return void
     *
     * @throws ErrorException If the call is denied by the effective rate limit, or its
     *                          configuration could not be resolved.
     */
    private function enforceRateLimit(
        mixed $tool,
        bool $toolExists,
        string $name,
        array $arguments,
        array $_meta,
        array &$meta
    ): void {
        if ($this->rateLimitGuard === null) {
            return;
        }

        $context = $toolExists
            ? RateLimitContext::forCall($name, $arguments, $_meta)
            : RateLimitContext::forUnknownTool($name, $arguments, $_meta);

        try {
            $status = $this->rateLimitGuard->check(
                $this->resolvePrimitiveObject($tool),
                $context,
                $this->getServer()->defaultRateLimit()
            );
        } catch (ErrorException $exception) {
            // Already a well-formed protocol error (e.g. a SelfRateLimited tool
            // signaling a specific condition itself) -- propagate it as-is rather
            // than masking its code/data behind a generic INTERNAL_ERROR below.
            throw $exception;
        } catch (\Throwable $exception) {
            // \Throwable, not just Exception: a misbehaving store/tool implementation
            // could just as easily raise a bare \Error (e.g. a TypeError from a type
            // contract violation) as an Exception, and this is still a server-side
            // problem either way, not something about this call's arguments.
            throw ErrorException::fromErrorCode(ErrorCodes::INTERNAL_ERROR, $exception, [
                'tool' => $name,
                'message' => $exception->getMessage(),
            ]);
        }
        if ($status === null) {
            return;
        }

        if (!$status->allowed) {
            throw new ErrorException(
                sprintf('Rate limit exceeded for tool "%s"', $name),
                McpErrorCodes::RATE_LIMITED->value,
                null,
                [
                    'tool' => $name,
                    'limit' => $status->limit,
                    'retryAfterSeconds' => $status->retryAfterSeconds,
                    'resetAt' => $status->resetAt,
                ]
            );
        }

        $meta['com.alcedo-rml/rateLimit'] = [
            'remaining' => $status->remaining,
            'limit' => $status->limit,
            'resetAt' => $status->resetAt,
        ];
    }

    /**
     * Wraps a raw tool return value in a {@see ContentBlock}, passing
     * content blocks through untouched and JSON-encoding non-scalars.
     *
     * @param mixed $content The value returned by the tool.
     *
     * @return ContentBlock
     */
    private function prepareContent(mixed $content): ContentBlock
    {
        if ($content instanceof ContentBlock) {
            return $content;
        }

        return new TextContent(is_scalar($content) ? $content : json_encode($content));
    }

    /**
     * Prepares the resolved tool for execution: wires up the request state,
     * input responses and `_meta` it asks for, and validates the arguments
     * against the tool's input schema when it declares one.
     *
     * @param mixed $tool The tool resolved from the container (an object or a [$object, $method] pair).
     * @param array $arguments The arguments the tool will be called with.
     * @param array $inputResponses The client's answers to a previous round of input requests.
     * @param string $requestState The opaque state token carried across round trips.
     * @param array $_meta The request's `_meta` bag.
     *
     * @return array A map with "isMetaProvider" and "isSchemaAware" flags describing the tool.
     *
     * @throws ValidationException If the arguments do not satisfy the tool's input schema.
     */
    private function preToolExecution(
        mixed $tool,
        array $arguments,
        array $inputResponses,
        string $requestState,
        array $_meta
    ): array {
        $isMetaProvider = false;
        $isSchemaAware = false;
        $theTool = $this->resolvePrimitiveObject($tool);
        if ($theTool) {
            $isMetaProvider = $theTool instanceof ProvideMeta;
            $this->wireMultiRoundTripRequest($theTool, $inputResponses, $requestState, $_meta);

            $isSchemaAware = $theTool instanceof SchemaAwareClass;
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

    /**
     * Runs after the tool has executed: validates the result against the
     * tool's output schema when it declares one, and merges any `_meta` the
     * tool contributes into the result's `_meta` bag.
     *
     * @param mixed $tool The tool resolved from the container.
     * @param mixed $content The tool's result (a content block or the raw structured value).
     * @param array $toolInfo The flags returned by {@see self::preToolExecution()}.
     * @param array $meta The result's `_meta` bag, updated in place.
     *
     * @return void
     *
     * @throws ValidationException If the result does not satisfy the tool's output schema.
     */
    private function postToolExecution(mixed $tool, mixed $content, array $toolInfo, array &$meta): void
    {
        $theTool = $this->resolvePrimitiveObject($tool);
        if ($theTool && $toolInfo['isSchemaAware']) {
            $outputSchema = call_user_func([get_class($theTool), 'getOutputSchema']);
            $this->schemaValidator->validateSchema($content, $outputSchema);
        }

        if ($theTool && $toolInfo['isMetaProvider']) {
            $meta += self::withoutReservedMetaKeys($theTool->getMeta());
        }
    }

    /**
     * Strips the `com.alcedo-rml/` namespace this package reserves for its own
     * `_meta` extensions (e.g. `com.alcedo-rml/rateLimit`) from a {@see ProvideMeta}
     * tool's own contribution, so a tool cannot forge an entry under a key this
     * package itself owns the meaning of — regardless of whether this call happens
     * to have already set that key itself (`$meta += ...` only protects an
     * already-set key; an unset one, e.g. when no rate limit config applies to this
     * call at all, would otherwise be free for the tool to fill in).
     *
     * @param array $meta The tool's own contributed `_meta` entries.
     *
     * @return array $meta, with every `com.alcedo-rml/`-prefixed key removed.
     */
    private static function withoutReservedMetaKeys(array $meta): array
    {
        return array_filter(
            $meta,
            static fn (int|string $key): bool => !(is_string($key) && str_starts_with($key, 'com.alcedo-rml/')),
            ARRAY_FILTER_USE_KEY
        );
    }
}
