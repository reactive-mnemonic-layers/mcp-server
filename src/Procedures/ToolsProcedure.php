<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\ProgressTransport;
use Alcedo\Rml\McpServer\Contract\ProvideMeta;
use Alcedo\Rml\McpServer\Contract\ProvideRateLimit;
use Alcedo\Rml\McpServer\Contract\RequireProgress;
use Alcedo\Rml\McpServer\Contract\SchemaAwareClass;
use Alcedo\Rml\McpServer\Contract\SelfRateLimited;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Contract\ToolCallValidator;
use Alcedo\Rml\McpServer\Exception\DeliberateErrorException;
use Alcedo\Rml\McpServer\Exception\HeaderMismatchException;
use Alcedo\Rml\McpServer\Exception\InvalidSchemaException;
use Alcedo\Rml\McpServer\Exception\ToolExecutionException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\McpErrorCodes;
use Alcedo\Rml\McpServer\Model\Content\ContentBlock;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
use Alcedo\Rml\McpServer\Model\MultiRoundTripWiringTrait;
use Alcedo\Rml\McpServer\Model\ReservedMetaNamespace;
use Alcedo\Rml\McpServer\Model\ReservedMetaTrait;
use Alcedo\Rml\McpServer\Model\ResolvesPrimitiveObjectTrait;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Progress\Progress;
use Alcedo\Rml\McpServer\Progress\ToolRun;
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
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;

/**
 * MCP procedure group exposing the "tools/*" JSON-RPC methods: "tools/list"
 * used by clients to discover the tools available on the server, and
 * "tools/call" used to execute one of them.
 */
final class ToolsProcedure implements McpProcedure, ServerAware, McpPrimitive
{
    use ServerAwareTrait;
    use ResolvesPrimitiveObjectTrait;
    use SanitizesCalledCodeErrorsTrait;
    use ChecksInputRequestsTrait;
    use MultiRoundTripWiringTrait;
    use ReservedMetaTrait;

    /**
     * The result content reported for a tool failure whose own message is withheld from
     * the client: anything a tool throws other than a {@see ToolExecutionException}.
     */
    public const string GENERIC_TOOL_ERROR_MESSAGE = 'The tool failed to complete the request.';

    /**
     * How many pages of the tool list are searched for a tool's schema at most, in case a
     * container's list never ends.
     */
    private const int MAX_SEARCHED_PAGES = 1000;

    /**
     * @var ToolCallValidator|null Checks each call before the tool runs, if set.
     */
    private ?ToolCallValidator $toolCallValidator = null;

    /**
     * @var ProgressTransport|null Sends the progress tools report, if set.
     */
    private ?ProgressTransport $progressTransport = null;

    /**
     * @var int The number of the last call.
     */
    private int $calls = 0;

    /**
     * @var \WeakMap<RequireProgress, int>|null The call whose state each tool object has.
     */
    private ?\WeakMap $wiredFor = null;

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
     * @param LoggerInterface|null $logger Receives the original exception, with its trace,
     *                                     whenever a tool or the rate limiter fails with an
     *                                     internal error whose details are withheld from the
     *                                     client -- the only place they are kept, since the
     *                                     JSON-RPC server does not carry an ErrorException's
     *                                     $previous into the response. STRONGLY
     *                                     RECOMMENDED: without one, anything raised by
     *                                     tool code running on client input -- any
     *                                     Exception or PHP \Error from a tool body, any
     *                                     Exception from its hooks or contract methods,
     *                                     anything raised under its own rate-limit check, an
     *                                     unregistered tool name, an argument binding
     *                                     error, a result breaking its output schema -- is
     *                                     not recorded anywhere, so that no client can
     *                                     flood a log. Only failures no client can trigger
     *                                     at will fall back to PHP's error_log(): a PHP
     *                                     \Error while resolving a registered tool, a
     *                                     rate-limit store/resolver/guard failure,
     *                                     a registered tool that cannot be built (except
     *                                     by a container-chosen ErrorException), and a
     *                                     tool schema that cannot be built.
     */
    public function __construct(
        private readonly ToolsContainer $toolsContainer,
        private readonly ?RateLimitGuard $rateLimitGuard = null,
        private readonly ?LoggerInterface $logger = null
    ) {
        $this->schemaValidator = new SchemaValidator();
    }

    /**
     * Sets what checks each call against the tool's input schema before the tool runs.
     *
     * @param ToolCallValidator|null $validator The validator, or null for no check.
     *
     * @return void
     */
    public function setToolCallValidator(?ToolCallValidator $validator): void
    {
        $this->toolCallValidator = $validator;
    }

    /**
     * Sets what sends the progress that tools report.
     *
     * @param ProgressTransport|null $transport The transport, or null to drop the reports.
     *
     * @return void
     */
    public function setProgressTransport(?ProgressTransport $transport): void
    {
        $this->progressTransport = $transport;
    }

    /**
     * Returns a page of the tools available on the server.
     *
     * @param array $_meta The request's `_meta` bag.
     * @param string $cursor An opaque cursor identifying the page of tools to return; empty
     *                       starts from the first page.
     *
     * @return ListToolsResult The page of tools and, unless it is the last one, the cursor
     *                         pointing at the next page.
     *
     * @throws ErrorException INVALID_PARAMS if the cursor is malformed (the container is
     *                        then not called). Otherwise if the container fails; only the
     *                        error code of what it raised reaches the client.
     */
    public function list(array $_meta, string $cursor = ''): ListToolsResult
    {
        // The client's own cursor is the error data, not the default page derived below.
        $context = ['cursor' => $cursor];
        if ($cursor === '') {
            $cursor = base64_encode('10|1');
        }
        // Computed before the container runs, so that it never sees a malformed cursor.
        $nextCursor = $this->nextCursor($cursor);
        $tools = $this->listFromCalledCode(
            fn (): array => $this->toolsContainer->list($cursor),
            'Tools container',
            $context
        );

        return new ListToolsResult('complete', $tools, $this->hasNextPage($tools, $nextCursor) ? $nextCursor : null);
    }

    /**
     * Tells whether the page after $tools holds further tools. Clients follow
     * `nextCursor` until it is absent, so returning one after the last page would keep
     * them paging forever.
     *
     * The container returns a plain array, which cannot say whether more follows, so it
     * is asked for the next page. The number of tools is deliberately not compared with
     * the page size: a container may use a page size of its own or return a short page
     * in the middle, and its remaining tools would then be silently hidden. Only an
     * empty page ends the list, as {@see ToolsContainer::list()} documents.
     *
     * @param array $tools The page just listed.
     * @param string $nextCursor The cursor of the page after it.
     *
     * @return bool False if the next page is empty or repeats this one, as with a
     *              container that ignores the cursor.
     */
    private function hasNextPage(array $tools, string $nextCursor): bool
    {
        if ($tools === []) {
            return false;
        }

        try {
            $nextTools = $this->toolsContainer->list($nextCursor);

            // Compared as the client would see them: descriptors may hold objects, which
            // a container can build anew on each call.
            return $nextTools !== [] && json_encode($nextTools) !== json_encode($tools);
        } catch (\Throwable) {
            // This page is fine, so it is still returned. The failure is reported and
            // logged if the client asks for the next page.
            return true;
        }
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
     * @return Result|ToolRun A {@see ToolRun} if the tool has reported progress to the client and
     *                        has not ended yet.
     *
     * @throws ErrorException
     */
    public function call(
        string $name,
        array $arguments = [],
        string $requestState = '',
        array $inputResponses = [],
        array $_meta = []
    ): Result|ToolRun {
        // Taken before any code of the application runs: that may wait, in an asynchronous host,
        // and another request may replace them meanwhile. This call would then go unchecked.
        $validator = $this->toolCallValidator;
        $progressTransport = $this->progressTransport;
        $meta = $this->getServer()->meta();
        $resolved = false;
        $toolExists = null;
        try {
            try {
                $tool = $this->toolsContainer->get($name);
                $resolved = true;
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
                    $toolExists = $this->toolExistsSafely($name);

                    try {
                        $this->enforceRateLimit(null, $toolExists, $name, $arguments, $_meta, $meta, $exception);
                    } catch (ErrorException $limiterError) {
                        // A denial still wins (anti-probing), but a limiter FAILURE (e.g.
                        // the store is down) must not mask the real resolution failure
                        // -- a misspelled tool name should still read as not-found.
                        if ($limiterError->getCode() === McpErrorCodes::RATE_LIMITED->value) {
                            throw $limiterError;
                        }
                    }
                }

                // A container exception, or a ValidationException (e.g. its constructor
                // building a model from malformed stored data), for a REGISTERED tool is
                // not the client's fault but a failure to build the tool: a logged server
                // fault (INTERNAL_ERROR). has() is asked for those, or reused from the
                // rate limiter above -- except for a NotFoundExceptionInterface with no
                // limiter configured: that plain miss stays free of any extra container
                // call (the zero-overhead guarantee), so in that one configuration a
                // registered tool's missing transitive dependency -- which PSR-11
                // containers also report as NotFound -- reads as METHOD_NOT_FOUND.
                // (An ErrorException that is ALSO a container exception carries a
                // container-chosen code: it skips this and keeps that code below.)
                if (($exception instanceof ContainerExceptionInterface || $exception instanceof ValidationException)
                    && !($exception instanceof ErrorException)
                ) {
                    $registered = $exception instanceof NotFoundExceptionInterface
                        ? ($toolExists ?? false)
                        : ($toolExists ??= $this->toolExistsSafely($name));
                    if ($registered) {
                        $this->logInternalError('Registered tool could not be built', $name, $exception);
                        throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, ['tool' => $name]);
                    }
                }

                // An ErrorException keeps the code the container (or the tool's
                // construction) chose, sanitized below. It may well be deliberate (e.g.
                // "tool disabled for your workspace"), which any client can trigger at
                // will, so it goes to a configured logger only -- at error level for a
                // registered tool, so a real construction failure stands out.
                if ($exception instanceof ErrorException && !($exception instanceof DeliberateErrorException)
                    && ($toolExists ??= $this->toolExistsSafely($name))
                ) {
                    $this->logToConfiguredLogger('error', 'Registered tool could not be built', $name, $exception);
                    throw $this->sanitizedProtocolError($exception, $name);
                }

                // A PSR-11 container exception (METHOD_NOT_FOUND), a deliberate
                // ErrorException, a client-facing ToolExecutionException and a PHP \Error
                // (INTERNAL_ERROR, logged) each have their own handling below. Anything
                // else get() throws is still a failure to RESOLVE the tool -- a protocol
                // error, not a tool result -- and its message may carry infrastructure
                // details, so it is withheld. For a REGISTERED tool (has() is PSR-11's
                // authoritative answer) it is a real server fault -- e.g. its constructor
                // failing to reach a database -- and is logged with the error_log()
                // fallback; for a made-up name, which any client can send at will, it goes
                // to a configured logger only, so it cannot flood that fallback. A
                // ValidationException (e.g. a container rejecting a malformed name) keeps
                // its INVALID_PARAMS handling below.
                if (!($exception instanceof ContainerExceptionInterface
                    || $exception instanceof ErrorException
                    || $exception instanceof ToolExecutionException
                    || $exception instanceof ValidationException
                    || $exception instanceof Error)) {
                    // Computed once and shared with the rate limiter above, so the bucket
                    // and the log destination can never disagree about this name.
                    $toolExists ??= $this->toolExistsSafely($name);
                    if ($toolExists) {
                        $this->logInternalError('Tool could not be resolved', $name, $exception);
                    } else {
                        $this->logToConfiguredLogger('error', 'Tool could not be resolved', $name, $exception);
                    }
                    throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, ['tool' => $name]);
                }

                throw $exception;
            }
            // Wired here, ahead of enforceRateLimit(), rather than inside
            // preToolExecution() (which runs after it, and used to be where this call
            // lived): a tool that is both SelfRateLimited/ProvideRateLimit AND a
            // MultiRoundTripRequest (or RequireMeta) needs its own
            // requestState/inputResponses/_meta already set by the time
            // checkRateLimit()/getRateLimit() runs, so it can treat its own
            // continuations specially (e.g. not counting a continuation of an
            // already-admitted call against its limit) by validating its own
            // requestState itself -- which the previous call order made impossible,
            // since the tool had nothing to read yet. Consequence: the state is wired
            // even for a call that is then denied, so a shared (singleton) tool keeps
            // that denied call's requestState/_meta until its next call overwrites it;
            // only call()'s own flow should read that state.
            $wire = fn (?object $theTool) => $this->wireMultiRoundTripRequest(
                $theTool,
                $inputResponses,
                $requestState,
                $_meta
            );
            $call = ++$this->calls;
            $theTool = $this->resolvePrimitiveObject($tool);
            if ($theTool instanceof RequireProgress) {
                $this->wiredFor ??= new \WeakMap();
                $this->wiredFor[$theTool] = $call;
            }
            $wire($theTool);
            $this->enforceRateLimit($tool, true, $name, $arguments, $_meta, $meta);
            $this->validateToolCall($validator, $tool, $name, $arguments);
            $toolInfo = $this->preToolExecution($tool, $name, $arguments);
            $run = fn (mixed $tool): Result => $this->runTool($tool, $name, $arguments, $toolInfo, $_meta, $meta);

            return $theTool instanceof RequireProgress
                ? $this->runWithProgress($progressTransport, $tool, $call, $wire, $run, $name, $arguments, $_meta, $meta)
                : $run($tool);
        } catch (\Throwable $exception) {
            return $this->failedCall($exception, $name, $arguments, $meta, $resolved, $toolExists);
        }
    }

    /**
     * Runs a tool that reports progress. If the client asked for it and the transport can send
     * it, the tool runs in a fiber, so that it can be paused while a report is sent.
     *
     * Another call can start during such a pause. The container may return the same object for
     * it, and would then have this call send its reports, and read the state, of the other client.
     * So every run gets its own copy, also without progress, so that a tool does not behave
     * differently then. It is only made here, because rate-limit hooks may count in the tool.
     *
     * @param ProgressTransport|null $transport The transport of this call, if it can send progress.
     * @param mixed $tool The tool resolved from the container: a {@see RequireProgress} object, a
     *                    pair of one and a method, or a closure made from a method of one.
     * @param int $call The number of this call.
     * @param \Closure(?object): void $wire Gives the tool object the state of this call.
     * @param \Closure(mixed): Result $run Runs it, see {@see self::runTool()}.
     * @param string $name The tool name.
     * @param array $arguments The arguments of the call.
     * @param array $_meta The request's `_meta` bag.
     * @param array $meta The result's `_meta` bag.
     *
     * @return Result|ToolRun The result, or the run if the tool has reported progress. Then the
     *                        result comes from there.
     *
     * @throws \Throwable Whatever the tool raised before its first report, for
     *                    {@see self::failedCall()}.
     */
    private function runWithProgress(
        ?ProgressTransport $transport,
        mixed $tool,
        int $call,
        \Closure $wire,
        \Closure $run,
        string $name,
        array $arguments,
        array $_meta,
        array $meta
    ): Result|ToolRun {
        $theTool = $this->resolvePrimitiveObject($tool);
        $isCloneable = new \ReflectionClass($theTool)->isCloneable();
        if ($isCloneable) {
            try {
                $copy = clone $theTool;
            } catch (\Throwable $exception) {
                // Its __clone() refuses: as if it were private.
                $this->logToConfiguredLogger('warning', 'Tool could not be cloned', $name, $exception);
                $isCloneable = false;
            }
        }
        if ($isCloneable) {
            $hasOwnState = $this->wiredFor[$theTool] === $call;
            $theTool = $copy;
            // Every shape that resolvePrimitiveObject() takes an object from.
            $tool = match (true) {
                $tool instanceof \Closure => $tool->bindTo($theTool),
                is_array($tool) => [$theTool, $tool[1]],
                default => $theTool,
            };
            // The original may have got the state of another call since: the rate limiter and the
            // container may wait, in an asynchronous host. Only then, because a tool may accept
            // its state just once, for example if it holds a nonce.
            if (!$hasOwnState) {
                $wire($theTool);
            }
        }

        $token = Progress::tokenFrom($_meta);
        if (!$isCloneable || $token === null || $transport?->acceptsProgress() !== true) {
            $theTool->setProgress(new Progress());

            return $run($tool);
        }

        // Here, because call() may have returned by now.
        $failed = fn (\Throwable $exception): Result => $this->failedCall(
            $exception,
            $name,
            $arguments,
            $meta,
            true,
            true
        );
        $toolRun = new ToolRun($token, static function () use ($run, $tool, $failed): Result {
            try {
                return $run($tool);
            } catch (\Throwable $exception) {
                return $failed($exception);
            }
        }, $failed);
        $theTool->setProgress($toolRun->progress);

        return $toolRun->start() ?? $toolRun;
    }

    /**
     * Invokes the tool and makes the result of what it returns.
     *
     * @param mixed $tool The tool resolved from the container.
     * @param string $name The tool name.
     * @param array $arguments The arguments of the call.
     * @param array $toolInfo What {@see self::preToolExecution()} returned.
     * @param array $_meta The request's `_meta` bag.
     * @param array $meta The result's `_meta` bag.
     *
     * @return Result
     *
     * @throws \Throwable Whatever is not a result, for {@see self::failedCall()}.
     */
    private function runTool(
        mixed $tool,
        string $name,
        array $arguments,
        array $toolInfo,
        array $_meta,
        array $meta
    ): Result {
        try {
            $content = $this->isInvokablePrimitive($tool) ? $tool(...$arguments) : $tool;
        } catch (ToolExecutionException $toolError) {
            // Explicitly client-facing: a tool execution error is reported in the
            // result (isError: true) so the model can see and react to it, as MCP
            // recommends.
            return new Tool(
                'complete',
                [$this->prepareContent($toolError->getMessage())],
                isError: true,
                meta: $meta
            );
        } catch (Exception $toolError) {
            // Any other exception the tool body raises -- its own or one from its
            // dependencies (a database, cache, HTTP or JSON-RPC client, a service
            // locator), this package's ErrorException, ValidationException (which
            // its model constructors and schema validator throw with the offending,
            // possibly internal, value) or a PSR container exception included -- is
            // still a tool execution error (isError: true), but its
            // message may carry infrastructure details, so the client only learns
            // that the tool failed. Logged to a configured logger only, never to the
            // error_log() fallback: tools routinely throw these for ordinary,
            // client-triggerable failures ("not found"), which would otherwise let
            // any client flood it.
            $this->logToConfiguredLogger('warning', 'Tool body threw an exception', $name, $toolError);

            return new Tool(
                'complete',
                [$this->prepareContent(self::GENERIC_TOOL_ERROR_MESSAGE)],
                isError: true,
                meta: $meta
            );
        } catch (Error $bindingError) {
            // The client's arguments not binding to the tool's parameters (an
            // unknown named parameter, too few arguments, a wrong argument type) is
            // the CLIENT's error, not a server fault: report it as INVALID_PARAMS,
            // with a safe message rather than PHP's own (which names internal
            // classes and files). Any other \Error from the body is INTERNAL_ERROR.
            if (!$this->isArgumentBindingError($bindingError)) {
                // Raised inside the tool body, which runs on client input (e.g. a
                // DivisionByZeroError from a client-supplied 0): logged to a
                // configured logger only, so no client can flood the error_log()
                // fallback with it.
                $this->logToConfiguredLogger('error', 'Tool body raised an internal error', $name, $bindingError);
                throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $bindingError, ['tool' => $name]);
            }

            // Usually a client mistake, but it can also be a server-side mismatch (e.g.
            // a declared input schema that no longer matches the tool's signature),
            // so it goes to a configured logger at info level -- never to the
            // error_log() fallback, which any client could otherwise flood.
            $this->logToConfiguredLogger('info', 'Tool arguments did not bind to its parameters', $name, $bindingError);
            throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $bindingError, [
                'tool' => $name,
                'validation_message' => "The arguments do not match the tool's parameters",
            ]);
        }
        if ($content instanceof Result) {
            // Returned exactly as the tool built it, deliberately without merging
            // $meta (which may by now carry rate-limit bookkeeping from
            // enforceRateLimit() above, consumed correctly regardless) into it:
            // a tool/container that returns its own Result already takes full
            // control of the response shape, the same way it already bypasses
            // ProvideMeta's merge via this exact pattern elsewhere in this
            // codebase (e.g. ResourcesProcedure::read()). The rate limit is still
            // enforced correctly either way; only the informational _meta
            // surfacing of the remaining allowance is unavailable on this path --
            // and, since this bypasses ReservedMetaTrait's filtering too, a tool
            // taking this path could itself embed a forged com.alcedo-rml/* entry
            // in its own Result; that is this same, already-accepted tradeoff, not
            // a new one, since the tool already has unrestricted control over
            // everything else in a Result it builds and returns itself.
            $this->assertClientSupportsInputRequests($content, $_meta, ['tool' => $name]);

            return $content;
        }
        $preparedContent = $this->prepareContent($content);
        $isStructuredContent = is_array($content) || (is_object($content) && !($content instanceof ContentBlock));
        $this->postToolExecution($tool, $name, $isStructuredContent ? $content : $preparedContent, $toolInfo, $meta);

        return new Tool('complete', [$preparedContent], $isStructuredContent ? $content : null, false, $meta);
    }

    /**
     * Classifies what was raised during a call: what the client may see of it, and where it is
     * logged.
     *
     * @param \Throwable $exception What was raised.
     * @param string $name The tool name.
     * @param array $arguments The arguments of the call.
     * @param array $meta The result's `_meta` bag.
     * @param bool $resolved Whether the container had returned the tool by then.
     * @param bool|null $toolExists Whether the tool is registered, or null if not asked yet.
     *
     * @return Tool The result for a failure that is reported as one.
     *
     * @throws ErrorException For any other failure.
     */
    private function failedCall(
        \Throwable $exception,
        string $name,
        array $arguments,
        array $meta,
        bool $resolved,
        ?bool $toolExists
    ): Tool {
        try {
            throw $exception;
        } catch (DeliberateErrorException $exception) {
            // Composed by this package (rate limiting, argument binding and input
            // validation, resolution, internal errors): passed to the client as-is.
            throw $exception;
        } catch (ToolExecutionException $exception) {
            // Client-facing wherever tool code raised it -- its body (handled above),
            // a hook or contract method such as ProvideMeta::getMeta() or
            // SelfRateLimited::checkRateLimit(), or its construction in get().
            return new Tool(
                'complete',
                [$this->prepareContent($exception->getMessage())],
                isError: true,
                meta: $meta
            );
        } catch (ErrorException $exception) {
            // Raised by code this package CALLS -- the container's get() (including
            // the tool's construction), a tool hook or contract method, a
            // SelfRateLimited/ProvideRateLimit check -- not composed here. Its code is
            // honored, so a container or hook can still choose e.g. INVALID_PARAMS or
            // METHOD_NOT_FOUND, but its message and data, which may be a dependency's
            // (an internal URL, a DSN), never reach the client. Logged to a configured
            // logger only: hooks receive client input, so this is client-triggerable.
            // (A tool's own RATE_LIMITED denial is logged at debug only.)
            $this->logCalledCodeProtocolError('warning', 'Tool code raised a protocol error', ['tool' => $name], $exception);
            throw $this->sanitizedProtocolError($exception, $name);
        } catch (ValidationException $exception) {
            // Likewise raised by code this package calls (a tool hook, the tool's
            // construction, a container rejecting a malformed name): this package's
            // own input-schema validation is reported where it runs, as a
            // DeliberateErrorException. Still the client's request being rejected, so
            // INVALID_PARAMS -- but without the message, which may hold an internal
            // value (e.g. a model constructor rejecting a stored URI).
            $this->logToConfiguredLogger('warning', 'Tool code rejected the request', $name, $exception);
            throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, ['tool' => $name]);
        } catch (Error $exception) {
            // The raw \Error message/code are deliberately NOT echoed into the
            // client-visible data: they are written for developers and routinely carry
            // internal class/method names, argument types and file paths. They are
            // recorded through the logger instead, with the error_log() fallback only
            // while resolving a REGISTERED tool. Anything raised after resolution (a
            // hook receiving client input, or this package's processing of what a hook
            // returned) or for a made-up name may be client-triggerable, so it goes to
            // a configured logger only.
            if ($resolved || !($toolExists ??= $this->toolExistsSafely($name))) {
                $this->logToConfiguredLogger('error', 'Tool call failed with an internal error', $name, $exception);
            } else {
                $this->logInternalError('Tool call failed with an internal error', $name, $exception);
            }
            throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, [
                'tool' => $name,
            ]);
        } catch (ContainerExceptionInterface $exception) {
            if ($resolved) {
                // Raised AFTER the tool was resolved -- e.g. a service lookup inside
                // getMeta() or setRequestState(): a hook failure, not "not found" for a
                // tool that exists (and may already have run).
                $this->logToConfiguredLogger('warning', 'Tool hook or contract method failed', $name, $exception);

                return new Tool(
                    'complete',
                    [$this->prepareContent(self::GENERIC_TOOL_ERROR_MESSAGE)],
                    isError: true,
                    meta: $meta
                );
            }

            // Logged to a configured logger only (made-up names are client-triggerable):
            // with no rate limiter, a registered tool's missing dependency reported as
            // NotFound also lands here, and must at least be visible to an operator.
            $this->logToConfiguredLogger('info', 'Tool not found', $name, $exception);
            throw DeliberateErrorException::of(ErrorCodes::METHOD_NOT_FOUND, $exception, [
                'tool' => $name,
                'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (Exception $exception) {
            // Reached by any other exception from the processing AROUND the tool body
            // (whose own exceptions are handled where it is invoked, above) -- e.g. a
            // tool's getInputSchema() or getMeta() failing, or its
            // MultiRoundTripRequest/RequireMeta hooks rejecting the request state or
            // _meta they are handed. Withheld from the client, and logged to a
            // configured logger only: those hooks receive client input, so a client
            // could otherwise flood the error_log() fallback with crafted state.
            $this->logToConfiguredLogger('warning', 'Tool hook or contract method failed', $name, $exception);

            return new Tool(
                'complete',
                [$this->prepareContent(self::GENERIC_TOOL_ERROR_MESSAGE)],
                isError: true,
                meta: $meta
            );
        }
    }

    /**
     * {@see SanitizesCalledCodeErrorsTrait::sanitizeCalledCodeError()} for a tool: only
     * the tool name as data, and this package's own rate-limit message.
     *
     * @param ErrorException $exception The error raised by tool or container code.
     * @param string $tool The tool being called.
     *
     * @return DeliberateErrorException
     */
    private function sanitizedProtocolError(ErrorException $exception, string $tool): DeliberateErrorException
    {
        return $this->sanitizeCalledCodeError(
            $exception,
            ['tool' => $tool],
            sprintf('Rate limit exceeded for tool "%s"', $tool)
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

    /**
     * @return string The primitive name under which the capabilities are advertised.
     */
    public function name(): string
    {
        return 'tools';
    }

    /**
     * @return array The capability flags advertised for the tools primitive. Empty:
     *               `listChanged` is added only if the server delivers change
     *               notifications (see {@see
     *               \Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure::capabilitiesOf()}).
     */
    public function capabilities(): array
    {
        return [];
    }

    /**
     * Computes and returns the next cursor based on the provided previous cursor.
     *
     * The cursor is opaque to clients but still untrusted input, so it is validated
     * here: it must be the base64 encoding of "<page size>|<page>", both non-negative
     * decimal integers, whose product (the offset a container derives from them) fits
     * in an integer.
     *
     * @param string $prevCursor The cursor value to determine the next position.
     *
     * @return string The calculated next cursor.
     *
     * @throws ErrorException INVALID_PARAMS if the cursor is malformed.
     */
    public function nextCursor(string $prevCursor): string
    {
        $decoded = base64_decode($prevCursor, true);
        if ($decoded !== false && preg_match('/^([0-9]{1,19})\|([0-9]{1,19})$/D', $decoded, $parts) === 1) {
            // 19 digits hold any integer. One out of range is cast to PHP_INT_MAX, which the
            // checks reject; without the limit, 309 digits or more would be cast to 0.
            $size = (int) $parts[1];
            $page = (int) $parts[2];
            if ($size < PHP_INT_MAX && $page < intdiv(PHP_INT_MAX, max(1, $size))) {
                return base64_encode($parts[1] . '|' . ($page + 1));
            }
        }

        throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, data: ['cursor' => $prevCursor]);
    }

    /**
     * Resolves and enforces the effective rate limit for this call via the configured
     * {@see RateLimitGuard}, throwing when denied, and otherwise merging the remaining
     * allowance into $meta so a successful result can surface it, under the
     * `com.alcedo-rml/rateLimit` key — not reserved by the MCP spec itself (unlike
     * `io.modelcontextprotocol/...` keys), but reserved by this package for its own
     * extensions (see {@see \Alcedo\Rml\McpServer\Model\ReservedMetaNamespace}) rather
     * than a bare `rateLimit`. A {@see ProvideMeta} tool cannot forge that key on the
     * normal response path: this call merges it into $meta before {@see
     * self::postToolExecution()} ever runs, and that method strips the whole
     * `com.alcedo-rml/` namespace (case-insensitively — see {@see
     * \Alcedo\Rml\McpServer\Model\ReservedMetaTrait}) from whatever a tool
     * contributes before merging it in -- not just this key, and not only when it
     * happens to already be set (`$meta += ...` would otherwise let an *unset* key,
     * e.g. when this call resolves no applicable config at all, through untouched).
     * This protection does NOT reach a tool that returns its own {@see Result}
     * directly from {@see self::call()} -- that path bypasses $meta entirely by
     * design (see the comment at that `instanceof Result` check), the same way it
     * already bypasses `ProvideMeta`'s own merge, so such a tool could still embed
     * a forged entry under this namespace in its own Result if it chose to.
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
     * @param \Throwable|null $previous The resolution failure that left this call with no
     *                                   constructed $tool to check (null when $tool was resolved
     *                                   normally), chained onto a RATE_LIMITED denial thrown here
     *                                   so that diagnostic context is not silently dropped merely
     *                                   because the rate limit, rather than the original resolution
     *                                   failure, happened to be what the client is told about.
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
        array &$meta,
        ?\Throwable $previous = null
    ): void {
        if ($this->rateLimitGuard === null) {
            return;
        }

        $context = $toolExists
            ? RateLimitContext::forCall($name, $arguments, $_meta)
            : RateLimitContext::forUnknownTool($name, $arguments, $_meta);

        $toolObject = $this->resolvePrimitiveObject($tool);
        try {
            // A static callable has no instance, but its class can still carry a
            // #[RateLimit] attribute, so fall back to the class itself.
            $status = $this->rateLimitGuard->check(
                $toolObject ?? $this->resolvePrimitiveClass($tool),
                $context,
                $this->getServer()->defaultRateLimit()
            );
        } catch (\Throwable $exception) {
            // Raised by the TOOL's own rate-limit hook: propagated for call() to
            // classify -- a ToolExecutionException is shown to the client, any other
            // ErrorException is sanitized to its code there. An ErrorException from the
            // store, key resolver or guard is NOT the tool's chosen error: it is a
            // limiter failure like any other, handled below.
            if (($exception instanceof ToolExecutionException || $exception instanceof ErrorException)
                && $this->raisedByToolRateLimitHook($exception, $toolObject)
            ) {
                throw $exception;
            }

            // \Throwable, not just Exception: a misbehaving store/tool implementation
            // could just as easily raise a bare \Error (e.g. a TypeError from a type
            // contract violation) as an Exception, and this is still a server-side
            // problem either way, not something about this call's arguments.
            //
            // The raw message is deliberately NOT echoed into the client-visible data:
            // a store failure's message routinely carries infrastructure details (a
            // hostname, a DSN, even credentials). It is recorded through the logger
            // instead (see logInternalError()).
            //
            // A tool that decides its own limit (SelfRateLimited/ProvideRateLimit)
            // runs that code on the client's arguments and _meta, so a failure RAISED
            // THERE is client-triggerable and goes to a configured logger only; a store,
            // key-resolver or guard failure -- even for such a tool, whose config the
            // store then consumes -- is a server fault and keeps the error_log() fallback.
            if ($this->raisedByToolRateLimitHook($exception, $toolObject)) {
                $this->logToConfiguredLogger('error', 'Tool rate-limit check failed', $name, $exception);
            } else {
                $this->logInternalError('Rate limit enforcement failed', $name, $exception);
            }
            throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, [
                'tool' => $name,
            ]);
        }
        if ($status === null) {
            return;
        }

        if (!$status->allowed) {
            throw DeliberateErrorException::of(
                McpErrorCodes::RATE_LIMITED,
                $previous,
                [
                    'tool' => $name,
                    'limit' => $status->limit,
                    'retryAfterSeconds' => $status->retryAfterSeconds,
                    'resetAt' => $status->resetAt,
                ],
                sprintf('Rate limit exceeded for tool "%s"', $name)
            );
        }

        $meta[ReservedMetaNamespace::PREFIX . 'rateLimit'] = [
            'remaining' => $status->remaining,
            'limit' => $status->limit,
            'resetAt' => $status->resetAt,
        ];
    }

    /**
     * Records an internal failure whose details are withheld from the client. This is
     * the only place they are kept: the JSON-RPC server builds the response from the
     * thrown ErrorException alone and does not retain its $previous.
     *
     * @param string $message A short, client-independent description.
     * @param string $tool The tool being called.
     * @param \Throwable $exception The original failure, logged with its trace.
     *
     * @return void
     */
    private function logInternalError(string $message, string $tool, \Throwable $exception): void
    {
        // Best-effort: a failing logger must never change which error the client gets
        // (nor mask a resolution failure on the unknown-tool path).
        try {
            if ($this->logger !== null) {
                $this->logger->error($message, ['tool' => $tool, 'exception' => $exception]);
            } else {
                // Without a logger, PHP's own error log still records the details, so
                // a default setup does not lose them entirely. The whole entry is
                // escaped onto one line -- backslashes included, so the escaping is
                // unambiguous: the tool name may be an unverified client string (the
                // unknown-tool path) and an exception message may embed client input,
                // and neither may forge separate log lines.
                error_log(addcslashes(
                    sprintf('%s [tool: %s]: %s', $message, $tool, $exception),
                    "\0..\37\177\\"
                ));
            }
        } catch (\Throwable) {
            // Deliberately ignored, see above.
        }
    }

    /**
     * Has the transport check the call, if it needs to. Runs after the rate limiter, like
     * the validation of the arguments, so that a rejected call is counted too.
     *
     * @param ToolCallValidator|null $validator The transport of this call, if it checks calls.
     * @param mixed $tool The tool resolved from the container.
     * @param string $name The tool name.
     * @param array $arguments The arguments of the call.
     *
     * @return void
     *
     * @throws DeliberateErrorException HEADER_MISMATCH if the check fails, INTERNAL_ERROR if
     *                                  the tool's schema cannot be found out.
     */
    private function validateToolCall(
        ?ToolCallValidator $validator,
        mixed $tool,
        string $name,
        array $arguments
    ): void {
        if ($validator === null) {
            return;
        }

        // The listed schema is the one clients build their requests from. A schema-aware tool
        // declares its own separately, which only counts here if the tool is not listed.
        $schema = $this->listedInputSchema($name);
        if ($schema === null) {
            $toolObject = $this->resolvePrimitiveObject($tool);
            $schema = $toolObject instanceof SchemaAwareClass
                ? $this->toolSchema($toolObject, 'getInputSchema', $name)
                : [];
        }

        try {
            // Through JSON, as the client sees it: a schema may hold objects.
            $schema = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            $this->logInternalError('Tool schema cannot be encoded', $name, $exception);
            throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, ['tool' => $name]);
        }

        try {
            $validator->validateToolCall($arguments, is_array($schema) ? $schema : []);
        } catch (HeaderMismatchException $exception) {
            throw DeliberateErrorException::of(
                McpErrorCodes::HEADER_MISMATCH,
                $exception,
                $exception->getData(),
                $exception->getMessage()
            );
        }
    }

    /**
     * Looks a tool's input schema up in the tool list.
     *
     * @param string $name The tool name.
     *
     * @return mixed The schema, an empty array for a tool without one, or null for a tool that
     *               is not listed.
     *
     * @throws DeliberateErrorException INTERNAL_ERROR if the tools cannot be listed: the call
     *                                  must not go on without the check.
     */
    private function listedInputSchema(string $name): mixed
    {
        try {
            $cursor = base64_encode('10|1');
            $previous = null;
            for ($page = 0; $page < self::MAX_SEARCHED_PAGES; $page++) {
                $tools = $this->toolsContainer->list($cursor);
                foreach ($tools as $tool) {
                    if (!is_array($tool)) {
                        $tool = json_decode(json_encode($tool, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
                    }
                    if (($tool['name'] ?? null) === $name) {
                        return $tool['inputSchema'] ?? [];
                    }
                }
                // Ends like the list the client sees (see hasNextPage()).
                $encoded = json_encode($tools, JSON_THROW_ON_ERROR);
                if ($tools === [] || $encoded === $previous) {
                    return null;
                }
                $previous = $encoded;
                $cursor = $this->nextCursor($cursor);
            }

            throw new \RuntimeException('The tool list does not end');
        } catch (\Throwable $exception) {
            $this->logInternalError('Tool schema could not be looked up', $name, $exception);
            throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, ['tool' => $name]);
        }
    }

    /**
     * Reads one of a SchemaAwareClass tool's declared schemas. A ValidationException
     * raised while BUILDING it (e.g. from this package's models, out of stored data)
     * is the tool's server-side fault, not the client's invalid params: a logged
     * INTERNAL_ERROR.
     *
     * @param object $tool The schema-aware tool.
     * @param string $getter "getInputSchema" or "getOutputSchema".
     * @param string $name The tool name.
     *
     * @return array
     */
    private function toolSchema(object $tool, string $getter, string $name): array
    {
        try {
            return call_user_func([get_class($tool), $getter]);
        } catch (ToolExecutionException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            // Static getters with no client input -- a ValidationException from a model,
            // a schema registry being unreachable, anything: a pure server fault, so it
            // keeps the error_log() fallback.
            $this->logInternalError('Tool schema could not be built', $name, $exception);
            throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, ['tool' => $name]);
        }
    }

    /**
     * Whether $exception was raised inside the tool's own rate-limit hook --
     * SelfRateLimited::checkRateLimit() or ProvideRateLimit::getRateLimit() -- rather
     * than by the store, key resolver or guard after (or around) it: true when that
     * hook is on the exception's stack, at any depth.
     *
     * @param \Throwable $exception The failure raised during rate-limit enforcement.
     * @param object|null $toolObject The resolved tool instance, if any.
     *
     * @return bool
     */
    private function raisedByToolRateLimitHook(\Throwable $exception, ?object $toolObject): bool
    {
        if (!($toolObject instanceof SelfRateLimited || $toolObject instanceof ProvideRateLimit)) {
            return false;
        }

        // Anything raised while the tool's own checkRateLimit()/getRateLimit() is on the
        // stack -- directly, via a factory or helper, or by a dependency the hook calls
        // (its own quota store) -- is the TOOL's code running on the client's input:
        // which class built the exception cannot reliably tell a helper from a
        // dependency, so the tool owns all of it. Only failures with no such frame (the
        // guard, the package's store or key resolver) are limiter failures.
        foreach ($exception->getTrace() as $frame) {
            if (in_array($frame['function'], ['checkRateLimit', 'getRateLimit'], true)
                && isset($frame['class'])
                && $toolObject instanceof $frame['class']
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * PSR-11's authoritative "is this tool registered?", treating a non-conforming
     * container whose has() itself throws as "not registered" -- the conservative
     * answer, since it decides both a rate-limit bucket and whether a failure may use
     * the error_log() fallback.
     *
     * @param string $name The tool name.
     *
     * @return bool
     */
    private function toolExistsSafely(string $name): bool
    {
        try {
            return $this->toolsContainer->has($name);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Logs to the configured logger only -- never to the error_log() fallback -- for
     * failures a client can trigger at will, and best-effort, like logInternalError():
     * a failing logger never changes the result the client gets.
     *
     * @param string $level The PSR-3 log level.
     * @param string $message A short, client-independent description.
     * @param string $tool The tool being called.
     * @param \Throwable $exception The original failure.
     *
     * @return void
     */
    private function logToConfiguredLogger(string $level, string $message, string $tool, \Throwable $exception): void
    {
        $this->logCalledCodeFailure($level, $message, ['tool' => $tool], $exception);
    }

    /**
     * Whether an \Error was raised by binding the client's arguments to the tool's
     * parameters at the call site -- as opposed to anywhere inside the tool itself.
     *
     * Distinguished by where it surfaced: an unknown named parameter, a named/positional
     * conflict, or an internal-function tool's argument error is raised in this file,
     * on the invocation line; a too-few-arguments or wrong-argument-type
     * error is raised on entry to the tool, so its first stack frame is the call made
     * from this file AND its message names that very function. An error from deeper
     * inside the tool has a first frame in the tool's own code; one the tool throws
     * itself, or a return-type error, does not name the tool's own parameters.
     *
     * @param Error $error The error raised while invoking the tool.
     *
     * @return bool
     */
    private function isArgumentBindingError(Error $error): bool
    {
        // Raised in this very file: only the invocation line itself runs here, so this
        // is PHP binding the arguments (an unknown named parameter, a named/positional
        // conflict) or an internal-function tool (e.g. `strlen(...)`) rejecting their
        // count, type or value (an argument TypeError/ValueError). Any other \Error an
        // internal function raises (a DivisionByZeroError, an extension error) is not.
        if ($error->getFile() === __FILE__) {
            return $error instanceof \ArgumentCountError
                || (($error instanceof \TypeError || $error instanceof \ValueError)
                    && str_contains($error->getMessage(), '(): Argument #'))
                || (get_class($error) === Error::class && (
                    str_starts_with($error->getMessage(), 'Unknown named parameter ')
                    || str_starts_with($error->getMessage(), 'Named parameter ')
                    || str_starts_with($error->getMessage(), 'Cannot use positional argument after named argument')
                ));
        }

        $frame = $error->getTrace()[0] ?? [];
        if (($frame['file'] ?? null) !== __FILE__) {
            return false;
        }

        // The name of an anonymous class has a NUL byte, where PHP cuts the name off in its
        // messages; in some of them, that includes the method.
        $function = explode("\0", (isset($frame['class']) ? $frame['class'] . '::' : '') . ($frame['function'] ?? ''))[0];

        return $error instanceof \ArgumentCountError
            ? str_starts_with($error->getMessage(), 'Too few arguments to function ' . $function)
            : $error instanceof \TypeError && str_starts_with($error->getMessage(), $function . '(): Argument #');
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
     * Prepares the resolved tool for execution: validates the arguments against the
     * tool's input schema when it declares one. The request state, input responses,
     * and `_meta` the tool asks for are wired in {@see self::call()} itself now,
     * ahead of this method -- specifically ahead of {@see self::enforceRateLimit()},
     * so a tool that is also `SelfRateLimited`/`ProvideRateLimit` can see them when
     * making its own rate-limit decision, which would already be too late if that
     * wiring stayed here instead.
     *
     * @param mixed $tool The tool resolved from the container (an object or a [$object, $method] pair).
     * @param string $name The tool name.
     * @param array $arguments The arguments the tool will be called with.
     *
     * @return array A map with "isMetaProvider" and "isSchemaAware" flags describing the tool.
     *
     * @throws DeliberateErrorException INVALID_PARAMS if the arguments do not satisfy the
     *                                   tool's input schema.
     */
    private function preToolExecution(mixed $tool, string $name, array $arguments): array
    {
        $isMetaProvider = false;
        $isSchemaAware = false;
        $theTool = $this->resolvePrimitiveObject($tool);
        if ($theTool) {
            $isMetaProvider = $theTool instanceof ProvideMeta;
            $isSchemaAware = $theTool instanceof SchemaAwareClass;
        }
        if ($isSchemaAware) {
            // $theTool && is redundant here (not just defensive): $isSchemaAware
            // is initialized false above and only ever set otherwise inside the
            // `if ($theTool)` block a few lines up, so it being true already
            // guarantees $theTool was truthy.
            $inputSchema = $this->toolSchema($theTool, 'getInputSchema', $name);
            try {
                // Also the parts that this call does not touch, so that a mistake in the schema
                // does not go unnoticed until some client sends the one argument.
                $this->schemaValidator->assertUsable($inputSchema);
                $this->schemaValidator->validateSchema($arguments, $inputSchema);
            } catch (InvalidSchemaException $exception) {
                throw $this->invalidSchema($exception, $name, 'input');
            } catch (ValidationException $exception) {
                // This package's own check of the CLIENT's arguments: its message
                // describes their mismatch with the declared schema, so it is shown.
                // (A rate-limited call that fails here does not surface the remaining
                // allowance enforceRateLimit() may already have written into $meta --
                // an error's data has never carried a result's _meta.)
                throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, [
                    'tool' => $name,
                    'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE),
                    'validation_message' => $exception->getMessage(),
                ]);
            }
            try {
                // Not only when there is a result to check: the tool would have run by then.
                $this->schemaValidator->assertUsable($this->toolSchema($theTool, 'getOutputSchema', $name));
            } catch (InvalidSchemaException $exception) {
                throw $this->invalidSchema($exception, $name, 'output');
            }
        }

        return [
            'isMetaProvider' => $isMetaProvider,
            'isSchemaAware' => $isSchemaAware,
        ];
    }

    /**
     * Reports a tool's schema that cannot be used: the server's fault, whatever the client
     * sent. The client is told why, as the specification requires for an unsupported
     * dialect. The reason only describes the schema, which is public in the tool list.
     *
     * @param InvalidSchemaException $exception The reason.
     * @param string $name The tool name.
     * @param string $kind "input" or "output".
     *
     * @return DeliberateErrorException
     */
    private function invalidSchema(InvalidSchemaException $exception, string $name, string $kind): DeliberateErrorException
    {
        $this->logInternalError(sprintf('Tool %s schema cannot be used', $kind), $name, $exception);

        return DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, [
            'tool' => $name,
            'validation_message' => $exception->getMessage(),
        ]);
    }

    /**
     * Runs after the tool has executed: validates the result against the
     * tool's output schema when it declares one, and merges any `_meta` the
     * tool contributes into the result's `_meta` bag.
     *
     * @param mixed $tool The tool resolved from the container.
     * @param string $name The tool name.
     * @param mixed $content The tool's result (a content block or the raw structured value).
     * @param array $toolInfo The flags returned by {@see self::preToolExecution()}.
     * @param array $meta The result's `_meta` bag, updated in place.
     *
     * @return void
     *
     * @throws DeliberateErrorException INTERNAL_ERROR if the result does not satisfy the
     *                                   tool's own output schema.
     */
    private function postToolExecution(mixed $tool, string $name, mixed $content, array $toolInfo, array &$meta): void
    {
        $theTool = $this->resolvePrimitiveObject($tool);
        // $theTool && is redundant on both branches below (not just defensive):
        // resolvePrimitiveObject() is a pure function of $tool, which is unchanged
        // since preToolExecution() computed $toolInfo from the very same value --
        // either flag being true there already guarantees $theTool is truthy here.
        if ($toolInfo['isSchemaAware']) {
            $outputSchema = $this->toolSchema($theTool, 'getOutputSchema', $name);
            try {
                $this->schemaValidator->validateSchema($content, $outputSchema);
            } catch (InvalidSchemaException $exception) {
                throw $this->invalidSchema($exception, $name, 'output');
            } catch (ValidationException $exception) {
                // The TOOL's result breaking its own declared contract is a server-side
                // fault, not the client's: INTERNAL_ERROR, with the details (which
                // describe the tool's output) logged rather than shown.
                $this->logToConfiguredLogger('error', 'Tool result does not match its output schema', $name, $exception);
                throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, ['tool' => $name]);
            }
        }

        if ($toolInfo['isMetaProvider']) {
            try {
                $providedMeta = $theTool->getMeta();
            } catch (ValidationException $exception) {
                // Typically a model built from stored data inside getMeta(): the tool's
                // fault, not the client's invalid params (the tool has already run).
                $this->logToConfiguredLogger('error', 'Tool meta could not be built', $name, $exception);
                throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, ['tool' => $name]);
            }
            $this->mergeProvidedMeta($meta, $providedMeta);
        }
    }
}
