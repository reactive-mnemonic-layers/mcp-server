# API reference

All public types, grouped by namespace. Every name is relative to `Alcedo\Rml\McpServer`.
The signatures are abbreviated. The PHPDoc in the source is the authoritative reference.

- [Root](#root)
- [Contract](#contract)
- [Repository](#repository)
- [Procedures](#procedures)
- [Transport](#transport)
- [Model](#model)
- [Result](#result)
- [RateLimit](#ratelimit)
- [Notification](#notification)
- [Validator](#validator)
- [Subscription](#subscription)
- [Progress](#progress)
- [Exception](#exception)
- [Utility](#utility)

## Root

| Type | Signature / members | Notes |
|------|---------------------|-------|
| `McpServer` | `__construct(McpProtocol $protocol, JsonRpc\Factory\RequestFactory $factory)`<br>`withTransport(Transport): self`<br>`inDevMode(): self`<br>`handle(Model\Server): Response\|BatchResponse`<br>`serve(Model\Server): void` | `handle()` throws `RuntimeException` when no transport is set. `serve()` returns on `EndOfInputException`. |
| `McpProtocol` (final) | `__construct(?ServerProcedure, ?ToolsProcedure, ?PromptsProcedure, ?ResourcesProcedure, ContainerInterface $provider, ?SubscriptionsProcedure = null, ?CompletionProcedure = null)`<br>`init(Model\Server, bool $streaming = true): void`<br>`const MCP_VERSION = '2026-07-28'` | Extends `JsonRpc\ProceduresCollection`, implements `ServerAware` |
| `McpErrorCodes` (enum: int) | `HEADER_MISMATCH = -32020`, `MISSING_REQUIRED_CLIENT_CAPABILITY = -32021`, `UNSUPPORTED_PROTOCOL = -32022`, `RATE_LIMITED = -31029` | `toAllowedCode(int): int` replaces a reserved code that must not be sent |
| `Role` (enum: string) | `User = 'user'`, `Assistant = 'assistant'` | |

## Contract

| Interface | Methods | Implemented by |
|-----------|---------|----------------|
| `Transport` | `validateInput()`, `read(): Request\|BatchRequest`, `validatePreExecution($request)`, `validatePostExecution($response)`, `write($response): int` | `Transport\*` |
| `StreamingTransport` | extends `Transport`; `stream(Subscription)`, `cancel(int\|string $requestId)` | `Transport\*` |
| `ProgressTransport` | extends `Transport`; `acceptsProgress(): bool`, `sendProgress(ToolRun)` | `Transport\*` |
| `ToolCallValidator` | `validateToolCall(array $arguments, array $inputSchema)` | `Transport\HttpTransport` |
| `McpProcedure` | `getProceduresMap(Server): array<string, array{class-string, string}>` | Every procedure group |
| `McpPrimitive` | `name(): string`, `capabilities(): array` | Tools, Prompts, Resources, Completion |
| `ServerAware` | `setServer(Server)`, `getServer(): ?Server` | `McpProtocol`, most procedures (via `Model\ServerAwareTrait`) |
| `NotificationEmitter` | `emit(Notification)`, `subscribe(SubscriptionFilter): NotificationQueue` | `Notification\InMemoryNotificationEmitter`, your own emitter |
| `NotificationQueue` | `drain(): Notification[]`, `close()` | Your own emitter's queues |
| `SchemaAwareClass` | `static getInputSchema(): array`, `static getOutputSchema(): array` | Tool objects |
| `ProvideMeta` | `getMeta(): array` | Tool objects, resources container, `Prompt` |
| `ProvideCacheHints` | `getCacheHints(string $method, array $params): ?Cache` | Resources container |
| `RequireMeta` | `setMeta(array)` | Tool objects, resources container, `Prompt` |
| `RequireProgress` | `setProgress(Progress)` | Tool objects |
| `MultiRoundTripRequest` | `setInputResponses(array)`, `setRequestState(string)` | Tool objects, resources container, `Prompt` |
| `ProvideInputRequests` | `getInputRequests(array $arguments): ?InputRequestsResult` | Your `Prompt` subclasses |
| `ProvideRateLimit` | `getRateLimit(RateLimitContext): ?RateLimitConfig` | Tool objects |
| `SelfRateLimited` | `checkRateLimit(RateLimitContext): RateLimitStatus` | Tool objects |
| `RateLimiterStore` | `consume(string $key, RateLimitConfig, int $tokens = 1): RateLimitStatus`, `peek(string $key, RateLimitConfig): RateLimitStatus` | Your store |
| `RateLimitKeyResolver` | `resolve(RateLimitContext, RateLimitScope): string` | `RateLimit\ToolOnlyRateLimitKeyResolver`, your resolver |
| `Model` | `properties(): array`, `meta(): array` | `Model\Server`, `Result\Result` |
| `Validator` | `validate(mixed $value): void` | `Validator\*` |
| `Annotations` | `toArray(): array` | `Result\Tool\ToolAnnotations` |
| `MetaAwareClass`, `IconsAwareClass`, `AnnotationsAwareClass` | `static getMeta()`, `static getIcons()`, `static getAnnotations()` | Helper contracts for class-level metadata |

## Repository

| Interface | Methods |
|-----------|---------|
| `ToolsContainer` extends PSR-11 | `list(string $cursor): array` (tool descriptor arrays, empty past the last page; called twice per `tools/list`); `get()` / `has()` |
| `PromptsContainer` extends PSR-11 | `list(string $cursor = ''): Prompt[]`; `get(): Prompt` / `has()` |
| `ResourcesContainer` | `list(string $cursor = ''): Resource[]`, `read(string $uri): ResourceContents[]\|Result`, `listTemplates(string $cursor = ''): ResourceTemplate[]` |
| `CompletionProvider` | `complete(PromptReference\|ResourceTemplateReference $ref, string $argumentName, string $argumentValue, array $contextArguments = []): array{values, total?, hasMore?}` |
| `ServerRepository` | `findByName(string $name, string $version = ''): ?Server`, `getDefault(): Server` |

## Procedures

| Class | Constructor | JSON-RPC methods |
|-------|-------------|------------------|
| `ServerProcedure` | `()` | `server/discover` → `discover(array $_meta)` |
| `ToolsProcedure` (final) | `(ToolsContainer, ?RateLimitGuard = null, ?LoggerInterface = null)` | `tools/list` → `list($_meta, $cursor = '')`; `tools/call` → `call($name, $arguments = [], $requestState = '', $inputResponses = [], $_meta = [])`. Also `nextCursor(string $prevCursor): string`, which throws `-32602` for a malformed cursor |
| `PromptsProcedure` | `(PromptsContainer, ?LoggerInterface = null)` | `prompts/list`, `prompts/get` → `get($name, $arguments = [], $requestState = '', $inputResponses = [], $_meta = [])` |
| `ResourcesProcedure` | `(ResourcesContainer, ?LoggerInterface = null)` | `resources/list`, `resources/read` → `read($uri, $requestState = '', $inputResponses = [], $_meta = [])`, `resources/templates/list` → `listTemplates()` |
| `CompletionProcedure` (final) | `(CompletionProvider, ?LoggerInterface = null)` | `completion/complete` → `complete(array $ref, array $argument, array $context = [], array $_meta = [])` |
| `SubscriptionsProcedure` (final) | `(NotificationEmitter, string[] $supported = [all], int $pollIntervalMs = 500, ?int $maxDurationMs = null, ?LoggerInterface = null)` | `subscriptions/listen` → `listen(array $_meta, array $notifications): Subscription` |
| `SanitizesCalledCodeErrorsTrait` | – | Internal error-translation helpers |

`ToolsProcedure::GENERIC_TOOL_ERROR_MESSAGE` is `'The tool failed to complete the request.'`.

## Transport

| Class | Constructor | Notes |
|-------|-------------|-------|
| `BaseTransport` (abstract) | `(mixed $input, mixed $output, ?LoggerInterface = null)` | Checks `_meta` in `validatePreExecution()` |
| `StdioTransport` | `(resource $input, resource $output, ?LoggerInterface = null)` | Newline-delimited JSON; EOF throws `EndOfInputException` |
| `HttpTransport` | `(RequestInterface $input, ResponseInterface $output, ?LoggerInterface = null, ?RequestValidatorInterface[] $validators = null, int $keepAliveMs = 15000)` | `getOutput(): ResponseInterface` |
| `EventStream` (final) | – | The body of a `subscriptions/listen` response: reading it waits for events |
| `Validation\RequestValidatorInterface` | `validate(RequestInterface): void` | |
| `Validation\OriginHeaderValidator` | `(array $allowedOrigins = [])` | Empty list: only loopback origins that match `Host` |
| `Validation\HttpMethodValidator` | `(array $allowedMethods = ['POST'])` | |
| `Validation\ContentTypeValidator` | `(array $supportedContentTypes = ['application/json'])` | |
| `Validation\AcceptHeaderValidator` | `(array $supportedMediaTypes = ['application/json'])` | |

## Model

| Class | Constructor / factories | Notes |
|-------|-------------------------|-------|
| `Server` | `(string $name, string $serverVersion, string $instructions = '', int $ttlMs = 0, string $cacheScope = 'public', array $supportedVersions = [], array $capabilities = [], ?RateLimitConfig $defaultRateLimit = null)` | `supportsVersion()`, `supportedVersions()`, `addSupportedVersion()`, `addCapability()`, `capabilities()`, `defaultRateLimit()`, `instructions()`, `serverName()`, `serverVersion()`, `properties()`, `meta()` |
| `Annotations` | `(Role[] $audience = [], ?float $priority = null, ?string $lastModified = null)` | Priority in 0–1; `lastModified` must parse as a date |
| `Icon` | `(string $src, ?string $mimeType = null, array $sizes = [], ?string $theme = null)` | `src` is `http(s)://` or `data:` |
| `ElicitRequest` (final) | `::form(string $message, array $requestedSchema)`, `::url(string $message, string $url)` | Serializes as `elicitation/create` |
| `ClientCapabilities` (final) | `::fromMeta(array $meta)` | `supports($capability, $feature = null): bool`, `missingFor(array $inputRequests): array` |
| `Notification` (final) | `(string $method, array $params = [])`, `::toolsListChanged()`, `::promptsListChanged()`, `::resourcesListChanged()`, `::resourceUpdated($uri)`, `::subscriptionsAcknowledged($filter)`, `::cancelled($requestId)` | `withSubscriptionId($id)` returns a marked copy |
| `SubscriptionFilter` (final) | `(bool $toolsListChanged = false, bool $promptsListChanged = false, bool $resourcesListChanged = false, string[] $resourceSubscriptions = [])`, `::fromArray()` | `subscribesToResource($uri)`, `matches(Notification)` |
| `PromptReference` (final) | `(string $name, ?string $title = null)`, `::fromArray()` | The name is validated |
| `ResourceTemplateReference` (final) | `(string $uri)`, `::fromArray()` | A non-empty URI |
| `ReservedMetaNamespace` | `const PREFIX = 'com.alcedo-rml/'` | |
| `MetaAwareTrait` | `getMeta()` over `protected array $meta` | |
| `RequestMetaAwareTrait` | `setMeta()`, `getRequestMeta()` | Implements `RequireMeta` |
| `ProgressAwareTrait` | `setProgress()`, `reportProgress($progress, $total = null, $message = null)` | Implements `RequireProgress` |
| `MultiRoundTripRequestTrait` | `get/setRequestState()`, `get/setInputResponses()` | Implements `MultiRoundTripRequest` |
| `ServerAwareTrait` | `setServer()`, `getServer()`, `assertServerIsSame()` | |
| `ReservedMetaTrait`, `MultiRoundTripWiringTrait`, `ResolvesPrimitiveObjectTrait` | – | Internal helpers |
| `Content\ContentBlock` | `type()`, `outputParameters()`, `static build($template, $arguments, $annotations)` | |
| `Content\TextContent` | `(string $text, ?Annotations = null, array $meta = [])` | |
| `Content\ImageContent`, `Content\AudioContent` | `(string $data, string $mimeType, ?Annotations = null, array $meta = [])` | base64 data |
| `Content\EmbeddedResource` | `(ResourceContents $resource, ?Annotations = null, array $meta = [])` | Wire type `resource` |
| `Content\ResourceLink` | `(string $uri, string $name, ?string $title, ?string $description, ?string $mimeType, ?int $size, ?Annotations, array $meta)` | |
| `Content\ContentTypes` (enum) | `TEXT`, `AUDIO`, `IMAGE`, `EMBEDDED_RESOURCE`, `RESOURCE_LINK`; `getClass()` | |
| `Resource\ResourceContents` (abstract) | `(string $uri, ?string $mimeType = null)`, `::create(array)`, `getUrlPart(string)` | |
| `Resource\TextResourceContents` | `(string $uri, string $text, ?string $mimeType = null)` | |
| `Resource\BlobResourceContents` | `(string $uri, string $blob, ?string $mimeType = null)` | base64 blob |

## Result

| Class | Constructor | Serialized properties |
|-------|-------------|-----------------------|
| `Result` (abstract) | `(string $resultType, array $meta)` | `resultType`, `_meta` (when not empty), `properties()` |
| `ServerResult` | `(string $resultType, Server $server)` | `supportedVersions`, `capabilities`, `instructions`, `ttlMs`, `cacheScope` |
| `InputRequestsResult` | `(array $inputRequests, string $requestState)` | `resultType: input_required`, `inputRequests`, `requestState`. At least one must not be empty |
| `CompleteResult` | `(string $resultType, string[] $values, ?int $total = null, ?bool $hasMore = null, array $meta = [])` | `completion` (at most 100 values) |
| `SubscriptionsListenResult` | `(string $resultType, string\|int $subscriptionId, array $meta = [])` | Everything is in `_meta` |
| `ListAwareCachedResult` (abstract) | `(resultType, items, name, ?nextCursor, ttlMs, cacheScope, meta, additionalProperties)` | `<name>`, `nextCursor`, `ttlMs`, `cacheScope` |
| `Tool\Tool` | `(string $resultType, ContentBlock[] $content, array\|object\|null $structuredContent = null, bool $isError = false, array $meta = [])` | `content`, `isError`, `structuredContent` |
| `Tool\ListToolsResult` | `(string $resultType, array $tools, ?string $nextCursor = null, int $ttlMs = 0, string $cacheScope = 'public', array $meta = [])` | `tools`, `nextCursor`, cache |
| `Tool\ToolAnnotations` | `(?string $title, ?bool $readOnlyHint, ?bool $destructiveHint, ?bool $idempotentHint, ?bool $openWorldHint)` | |
| `Prompt\Prompt` | `(string $name, ?string $title, ?string $description, PromptArgument[] $arguments, Icon[] $icons, array $meta, PromptMessage[] $messages, array $additionalProperties)` | `buildPromptMessages(array $arguments, ?Annotations)` |
| `Prompt\PromptArgument` | `(string $name, ?string $title = null, ?string $description = null, bool $required = false)` | |
| `Prompt\PromptMessage` | `(Role $role, string $messageTemplate, ContentTypes $contentType = TEXT, ?Annotations $annotations = null)` | `buildPromptMessage(array $arguments, ?Annotations)` |
| `Prompt\GetPromptResult` | `(string $resultType, PromptMessage[] $messages, ?string $description = null, array $meta = [], array $additionalProperties = [])` | |
| `Prompt\ListPromptsResult` | as `ListAwareCachedResult` | `prompts` |
| `Resource\Resource` (final) | `(string $uri, string $name, ?string $title, ?string $description, ?string $mimeType, ?int $size, ?Annotations, Icon[] $icons)` | |
| `Resource\ResourceTemplate` (final) | `(string $uriTemplate, string $name, ?string $title, ?string $description, ?string $mimeType, ?Annotations, Icon[] $icons)` | |
| `Resource\ReadResourceResult` | `(string $resultType, ResourceContents[] $contents, int $ttlMs = 0, string $cacheScope = 'public', array $meta = [], array $additionalProperties = [])` | `contents`, cache |
| `Resource\ListResourceResult`, `Resource\ListResourceTemplatesResult` | as `ListAwareCachedResult` | `resources`, `resourceTemplates` |

## RateLimit

| Type | Signature | Notes |
|------|-----------|-------|
| `RateLimitGuard` (final) | `(RateLimiterStore $store, ?RateLimitKeyResolver $keyResolver = null)`<br>`check(object\|string\|null $tool, RateLimitContext, ?RateLimitConfig $serverDefault = null): ?RateLimitStatus` | `null` means unlimited |
| `RateLimitConfig` (final, readonly) | `(int\|float\|string\|bool $limit, int\|float\|string\|bool $interval, RateLimitPolicy = FIXED_WINDOW, int\|float\|string\|bool\|null $burst = null, RateLimitScope = PER_TOOL_CLIENT)` | Properties: `limit`, `intervalSeconds`, `burst`, `policy`, `scope` |
| `RateLimit` (attribute, `TARGET_CLASS`) | Same arguments as `RateLimitConfig` | `->config` |
| `RateLimitStatus` (final, readonly) | `(bool $allowed, int $remaining, int $limit, int $retryAfterSeconds = 0, int $resetAt = 0)` | |
| `RateLimitContext` (final, readonly) | `::forCall($toolName, $arguments, $meta)`, `::forUnknownTool(...)`; `argumentsHash()` | `toolName`, `arguments`, `meta`, `toolExists`; `UNKNOWN_TOOL_SENTINEL = 'unknown-tool'` |
| `RateLimitPolicy` (enum) | `FIXED_WINDOW`, `SLIDING_WINDOW`, `TOKEN_BUCKET` | |
| `RateLimitScope` (enum) | `GLOBAL`, `PER_TOOL`, `PER_CLIENT`, `PER_TOOL_CLIENT`, `PER_IDENTITY` | |
| `ToolOnlyRateLimitKeyResolver` (final) | `resolve()` → `global`, `tool:<name>` or `unknown-tool` | The default resolver |

## Notification

| Class | Notes |
|-------|-------|
| `InMemoryNotificationEmitter` (final) | Passes notifications to the subscriptions of the same process. |

## Validator

| Class | Purpose |
|-------|---------|
| `SchemaValidator` | `validate($schema, $label)` checks that a value is a JSON Schema object. `validateSchema(ContentBlock\|array $value, array $schema)` validates a value against a JSON Schema in the 2020-12 or draft-07 dialect. `assertUsable(array $schema)` only checks the schema. See [Tools](tools.md#supported-json-schema). |
| `NameValidator` | `validate($name, $label = 'name')`: `^[A-Za-z0-9_-]+$` |
| `IconsValidator` | Every entry must be an `Icon` |

## Subscription

| Class | Purpose |
|-------|---------|
| `Subscription` (final) | One open `subscriptions/listen` stream. `next(): (Notification\|Response)[]`, `end(): ?Response`, `cancel()`, `hasEnded()`, `id()`, `->filter`, `->pollIntervalMs` |

## Progress

| Class | Purpose |
|-------|---------|
| `Progress` (final) | What a tool reports to. `report(int\|float $progress, int\|float\|null $total = null, ?string $message = null)`. Without arguments, `new Progress()` drops every report, for tests |
| `ToolRun` (final) | A tool that has reported progress. `next(): (Notification\|Response)[]`, `cancel()`, `hasEnded()`, `response(): ?Response` |

## Exception

| Exception | Extends | Used for |
|-----------|---------|----------|
| `ProcedureException` | `Exception` | Transport-level failure with `getData()` and `getHttpCode()` |
| ↳ `BatchRequestNotSupportedException` | | Batch rejected (`400`) |
| ↳ `InvalidRequestException` | | The message is not a valid JSON-RPC request (`-32600`, `400`). `requestId()` is its id, if usable; `isNotification()` tells that it must not be answered |
| ↳ `HeaderMismatchException` | | `-32020`, `400` |
| ↳ `MissingHeaderException` | | A required header is missing (`400`) |
| ↳ `UnsupportedContentTypeException` | | `415` |
| ↳ `UnsupportedHttpMethodException` | | `405` |
| ↳ `NotAcceptableException` | | `406` |
| ↳ `OriginNotAllowedException` | | `403` |
| ↳ `UnsupportedProtocolVersionError` | | Describes a version mismatch (`-32022`, `400`). `McpServer` raises it for every method, before the procedure runs. `ServerProcedure::discover()`, when called directly, throws a `DeliberateErrorException` that has this exception as `previous`. |
| `ValidationException` | `Exception` | A model or schema is invalid |
| `InvalidInputRequestsException` | `ValidationException` | A tool, prompt or resources container asks for input in a way MCP does not allow |
| `InvalidSchemaException` | `ValidationException` | A tool's JSON Schema is malformed, or uses an unsupported dialect or keyword |
| ↳ `MissingPromptArgumentException` (final) | | `->argumentName` |
| `ResourceNotFoundException` | `JsonRpc\Exception\ErrorException` | Thrown by a resources container for a missing resource (`-32602`) |
| `ToolExecutionException` | `RuntimeException` | A tool error that the client should see (`isError: true`) |
| `InputReadFailedException` | `RuntimeException` | The input could not be read or parsed (`-32700`) |
| `OutputWriteFailedException` | `RuntimeException` | The output could not be written |
| `EndOfInputException` | `RuntimeException` | The stream ended (stops `serve()`) |
| `ServerAssertingException` | `InvalidArgumentException` | A different server was passed to `assertServerIsSame()` |
| `DeliberateErrorException` (final, `@internal`) | `JsonRpc\Exception\ErrorException` | An error the library composed itself |

## Utility

| Type | Purpose |
|------|---------|
| `Cache` (readonly) | `(int $ttlMs, string $scope)`; serializes `ttlMs` and `cacheScope`. Throws `ValidationException` if `$ttlMs < 0` or `$scope` is not in `Cache::SCOPES` (`"public"`, `"private"`) |
| `CacheTrait` | `initCache()`, `ttlMs()`, `cacheScope()` |
