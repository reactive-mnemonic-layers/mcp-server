# Architecture

This document explains how the library is built: its layers, the main classes and how
they relate, and how a request moves through them.

- [Layers](#layers)
- [Package map](#package-map)
- [Core classes](#core-classes)
- [Procedure groups](#procedure-groups)
- [Extension points (contracts)](#extension-points-contracts)
- [Transports](#transports)
- [Rate limiting](#rate-limiting)
- [Request lifecycle](#request-lifecycle)
- [Protocol initialisation](#protocol-initialisation)
- [The stdio serve loop](#the-stdio-serve-loop)
- [Design decisions](#design-decisions)

## Layers

```mermaid
flowchart TB
    subgraph L1[Transport layer]
        STDIO[StdioTransport]
        HTTP[HttpTransport + Validation/*]
    end
    subgraph L2[Server layer]
        MS[McpServer]
        RPC["JsonRpc\Server<br/>(alcedo-rml/json-rpc-server)"]
    end
    subgraph L3[Protocol layer]
        MP["McpProtocol<br/>(ProceduresCollection)"]
        PROC["Procedures/*<br/>Server · Tools · Prompts · Resources · Completion · Subscriptions"]
    end
    subgraph L4[Domain layer]
        MODELS["Model/* · Result/*<br/>validated value objects"]
        RL["RateLimit/*"]
        VAL["Validator/*"]
    end
    subgraph L5[Your application]
        REPO["Repository/* implementations<br/>ToolsContainer · PromptsContainer · ResourcesContainer<br/>CompletionProvider · NotificationEmitter"]
        STORE["RateLimiterStore · RateLimitKeyResolver"]
        PSR11[PSR-11 service container]
    end

    STDIO & HTTP --> MS
    MS --> RPC --> MP --> PROC
    PROC --> MODELS & RL & VAL
    PROC --> REPO
    RL --> STORE
    MP -. resolves procedures .-> PSR11
```

| Layer | Responsibility | Knows about |
|-------|----------------|-------------|
| Transport | Framing, channel validation (HTTP headers, streams), HTTP status | JSON-RPC DTOs |
| Server | The read, validate, execute, write cycle; turning failures into error responses | Transport, `McpProtocol` |
| Protocol | Mapping MCP method names to procedure methods; advertising capabilities | Procedure groups |
| Procedures | MCP semantics: validation, results, error sanitising, rate limiting | Contracts, models |
| Domain | Value objects that validate themselves | Nothing above them |
| Application | Your data and infrastructure | The contracts only |

## Package map

| Namespace (`Alcedo\Rml\McpServer\…`) | Contents |
|--------------------------------------|----------|
| *(root)* | `McpServer`, `McpProtocol`, `McpErrorCodes`, `Role` |
| `Contract` | Interfaces the library consumes or that primitives can implement |
| `Repository` | Interfaces your data sources implement |
| `Procedures` | One class per MCP method group, plus `SanitizesCalledCodeErrorsTrait` |
| `Transport`, `Transport\Validation` | stdio and HTTP transports, HTTP request validators |
| `Model`, `Model\Content`, `Model\Resource` | `Server`, content blocks, resource contents, annotations, icons, notifications, helper traits |
| `Result`, `Result\Tool`, `Result\Prompt`, `Result\Resource` | Response objects and definitions (`Prompt`, `Resource`, …) |
| `RateLimit` | `RateLimitGuard`, config/status/context value objects, the `#[RateLimit]` attribute |
| `Notification` | `InMemoryNotificationEmitter` |
| `Subscription` | `Subscription`, the messages of one open stream and their order |
| `Progress` | `Progress`, what a tool reports to, and `ToolRun`, the messages of a tool that reports progress |
| `Validator` | JSON Schema subset, names, icons |
| `Exception` | Library exceptions |
| `Utility` | Cache hints (`Cache`, `CacheTrait`) |

## Core classes

```mermaid
classDiagram
    direction LR
    class McpServer {
        -transport: ?Transport
        -rpcServer: JsonRpc\Server
        -debug: bool
        +__construct(McpProtocol, RequestFactory)
        +withTransport(Transport) self
        +inDevMode() self
        +handle(Server) Response|BatchResponse
        +serve(Server) void
        -writeErrorResponse(exception, request) Response
    }
    class ProceduresCollection {
        <<JsonRpc>>
        +add(name, procedure)
        +get(name) callable
        +has(name) bool
    }
    class McpProtocol {
        <<final>>
        +MCP_VERSION = "2026-07-28"
        +init(Server, streaming) void
        -loadProcedureMap(?McpProcedure) void
    }
    class Server {
        -name: string
        -serverVersion: string
        -instructions: string
        -supportedVersions: string[]
        -capabilities: array
        -defaultRateLimit: ?RateLimitConfig
        +supportsVersion(v) bool
        +addSupportedVersion(v)
        +addCapability(name, flags)
        +meta() array
        +properties() array
    }
    class Transport {
        <<interface>>
    }
    class ServerAware {
        <<interface>>
        +setServer(Server)
        +getServer() ?Server
    }
    class ContainerInterface {
        <<PSR-11>>
    }

    McpServer --> McpProtocol
    McpServer --> Transport
    McpServer ..> Server : handles for
    ProceduresCollection <|-- McpProtocol
    ServerAware <|.. McpProtocol
    McpProtocol --> ContainerInterface : resolves procedure classes
    McpProtocol o-- "0..6" McpProcedure
    McpProtocol --> Server
```

- **`McpServer`** is the only class an application calls. `handle()` processes exactly one
  message, and `serve()` loops over `handle()` until the input ends.
- **`McpProtocol`** extends the JSON-RPC `ProceduresCollection`. Each method is stored as
  `[ProcedureClass::class, 'method']` and resolved from the PSR-11 container the first time
  it is called.
- **`Model\Server`** describes the server and collects the protocol versions and capabilities
  while the protocol is initialised.

## Procedure groups

```mermaid
classDiagram
    class McpProcedure {
        <<interface>>
        +getProceduresMap(Server) array
    }
    class McpPrimitive {
        <<interface>>
        +name() string
        +capabilities() array
    }
    class ServerAware {
        <<interface>>
    }

    class ServerProcedure {
        +discover(_meta) Result
    }
    class ToolsProcedure {
        <<final>>
        +GENERIC_TOOL_ERROR_MESSAGE
        +list(_meta, cursor) ListToolsResult
        +call(name, arguments, requestState, inputResponses, _meta) Result
        +nextCursor(prev) string
    }
    class PromptsProcedure {
        +list(_meta, cursor) ListPromptsResult
        +get(name, arguments, requestState, inputResponses, _meta) Result
    }
    class ResourcesProcedure {
        +list(_meta, cursor) ListResourceResult
        +listTemplates(_meta, cursor) ListResourceTemplatesResult
        +read(uri, requestState, inputResponses, _meta) Result
    }
    class CompletionProcedure {
        <<final>>
        +complete(ref, argument, context, _meta) CompleteResult
    }
    class SubscriptionsProcedure {
        <<final>>
        +listen(_meta, notifications) Subscription
        +capabilitiesOf(primitive) array
    }

    McpProcedure <|.. ServerProcedure
    McpProcedure <|.. ToolsProcedure
    McpProcedure <|.. PromptsProcedure
    McpProcedure <|.. ResourcesProcedure
    McpProcedure <|.. CompletionProcedure
    McpProcedure <|.. SubscriptionsProcedure
    McpPrimitive <|.. ToolsProcedure
    McpPrimitive <|.. PromptsProcedure
    McpPrimitive <|.. ResourcesProcedure
    McpPrimitive <|.. CompletionProcedure
    ServerAware <|.. ServerProcedure
    ServerAware <|.. ToolsProcedure
    ServerAware <|.. PromptsProcedure
    ServerAware <|.. ResourcesProcedure

    ToolsProcedure --> ToolsContainer
    ToolsProcedure --> RateLimitGuard : optional
    ToolsProcedure --> SchemaValidator
    SchemaValidator --> OpisJsonSchema : opis/json-schema
    PromptsProcedure --> PromptsContainer
    ResourcesProcedure --> ResourcesContainer
    CompletionProcedure --> CompletionProvider
    SubscriptionsProcedure --> NotificationEmitter
```

| Group | Methods | Capability key |
|-------|---------|----------------|
| `ServerProcedure` | `server/discover` | – |
| `ToolsProcedure` | `tools/list`, `tools/call` | `tools` |
| `PromptsProcedure` | `prompts/list`, `prompts/get` | `prompts` |
| `ResourcesProcedure` | `resources/list`, `resources/read`, `resources/templates/list` | `resources` |
| `CompletionProcedure` | `completion/complete` | `completions` |
| `SubscriptionsProcedure` | `subscriptions/listen` | – |

The JSON-RPC server binds request `params` to the method parameters **by name**. That is
why every procedure method takes `array $_meta`.

Procedures share behaviour through traits:

| Trait | Used by | Purpose |
|-------|---------|---------|
| `Model\ServerAwareTrait` | Server, Tools, Prompts, Resources, `McpProtocol` | Holds the `Server`; `assertServerIsSame()` |
| `Procedures\SanitizesCalledCodeErrorsTrait` | Tools, Prompts, Resources, Completion | Translates and logs errors from called code |
| `Procedures\ChecksInputRequestsTrait` | Tools, Prompts, Resources | Checks input requests against the client's capabilities |
| `Model\MultiRoundTripWiringTrait` | Tools, Resources | Passes `requestState`, `inputResponses` and `_meta` to a primitive |
| `Model\ReservedMetaTrait` | Tools, Prompts, Resources, `Prompt` | Merges contributed `_meta`, removing `com.alcedo-rml/` keys |
| `Model\ResolvesPrimitiveObjectTrait` | Tools | Decides whether a tool value can be run and finds its object or class |

## Extension points (contracts)

```mermaid
classDiagram
    direction TB
    class ToolsContainer {
        <<interface>>
        +list(cursor) array
    }
    class PromptsContainer {
        <<interface>>
        +list(cursor) Prompt[]
    }
    class ContainerInterface {
        <<PSR-11>>
        +get(id)
        +has(id)
    }
    class ResourcesContainer {
        <<interface>>
        +list(cursor)
        +read(uri)
        +listTemplates(cursor)
    }
    class CompletionProvider {
        <<interface>>
        +complete(ref, name, value, context) array
    }
    class ServerRepository {
        <<interface>>
        +findByName(name, version) ?Server
        +getDefault() Server
    }
    class NotificationEmitter {
        <<interface>>
        +emit(Notification)
        +subscribe(SubscriptionFilter) NotificationQueue
    }
    ContainerInterface <|-- ToolsContainer
    ContainerInterface <|-- PromptsContainer

    class SchemaAwareClass {
        <<interface>>
        +getInputSchema()$ array
        +getOutputSchema()$ array
    }
    class ProvideMeta {
        <<interface>>
        +getMeta() array
    }
    class RequireMeta {
        <<interface>>
        +setMeta(array)
    }
    class RequireProgress {
        <<interface>>
        +setProgress(Progress)
    }
    class ProvideCacheHints {
        <<interface>>
        +getCacheHints(method, params) ?Cache
    }
    class MultiRoundTripRequest {
        <<interface>>
        +setInputResponses(array)
        +setRequestState(string)
    }
    class ProvideInputRequests {
        <<interface>>
        +getInputRequests(arguments) ?InputRequestsResult
    }
    class ProvideRateLimit {
        <<interface>>
        +getRateLimit(ctx) ?RateLimitConfig
    }
    class SelfRateLimited {
        <<interface>>
        +checkRateLimit(ctx) RateLimitStatus
    }
    class RateLimiterStore {
        <<interface>>
        +consume(key, config, tokens)
        +peek(key, config)
    }
    class RateLimitKeyResolver {
        <<interface>>
        +resolve(ctx, scope) string
    }
```

The contracts fall into three groups:

1. **Data sources** (`Repository\*`, `NotificationEmitter`): implemented by your
   application and passed to the procedure groups.
2. **Primitive capabilities** (`SchemaAwareClass`, `ProvideMeta`, `RequireMeta`, `RequireProgress`,
   `MultiRoundTripRequest`, `ProvideInputRequests`, `ProvideRateLimit`, `SelfRateLimited`, `ProvideCacheHints`): optional interfaces a
   **tool object** (or a `Prompt`, or a resources container) implements to take part in
   more of the pipeline. The procedures detect them with `instanceof`.
3. **Infrastructure** (`Transport`, `RateLimiterStore`, `RateLimitKeyResolver`,
   `RequestValidatorInterface`): swappable technical components.

The library also defines `MetaAwareClass`, `IconsAwareClass`, `AnnotationsAwareClass`,
`Annotations`, `Model` and `Validator`. These are small helper contracts for models.

## Transports

```mermaid
classDiagram
    class Transport {
        <<interface>>
        +validateInput()
        +read() Request|BatchRequest
        +validatePreExecution(request)
        +validatePostExecution(response)
        +write(response) int
    }
    class BaseTransport {
        <<abstract>>
        #input
        #output
        #logger
        +validatePreExecution(request) checks _meta
        +validatePostExecution(response) no-op
        #log(message, level, context)
    }
    class StreamingTransport {
        <<interface>>
        +stream(Subscription)
        +cancel(requestId)
    }
    class ProgressTransport {
        <<interface>>
        +acceptsProgress() bool
        +sendProgress(ToolRun)
    }
    class ToolCallValidator {
        <<interface>>
        +validateToolCall(arguments, inputSchema)
    }
    class StdioTransport {
        +read(): one non-blank line, sends notifications while waiting
        +write(): JSON + newline
    }
    class HttpTransport {
        -validators: RequestValidatorInterface[]
        +validateInput(): runs the validators
        +validatePreExecution(): + MCP headers
        +validatePostExecution(): sets 202/4xx
        +getOutput() ResponseInterface
    }
    class RequestValidatorInterface {
        <<interface>>
        +validate(RequestInterface)
    }
    Transport <|.. BaseTransport
    BaseTransport <|-- StdioTransport
    BaseTransport <|-- HttpTransport
    Transport <|-- StreamingTransport
    StreamingTransport <|.. StdioTransport
    StreamingTransport <|.. HttpTransport
    Transport <|-- ProgressTransport
    ProgressTransport <|.. StdioTransport
    ProgressTransport <|.. HttpTransport
    ToolCallValidator <|.. HttpTransport
    HttpTransport o-- RequestValidatorInterface
    RequestValidatorInterface <|.. OriginHeaderValidator
    RequestValidatorInterface <|.. HttpMethodValidator
    RequestValidatorInterface <|.. ContentTypeValidator
    RequestValidatorInterface <|.. AcceptHeaderValidator
```

## Rate limiting

```mermaid
classDiagram
    class RateLimitGuard {
        <<final>>
        -store: RateLimiterStore
        -keyResolver: RateLimitKeyResolver
        -attributeConfigCache$: array
        +check(tool, RateLimitContext, ?RateLimitConfig) ?RateLimitStatus
    }
    class RateLimitConfig {
        <<readonly>>
        +limit
        +intervalSeconds
        +burst
        +policy
        +scope
    }
    class RateLimitStatus {
        <<readonly>>
        +allowed
        +remaining
        +limit
        +retryAfterSeconds
        +resetAt
    }
    class RateLimitContext {
        <<readonly>>
        +toolName
        +arguments
        +meta
        +toolExists
        +forCall()$
        +forUnknownTool()$
        +argumentsHash() string
    }
    class RateLimit {
        <<attribute>>
        +config: RateLimitConfig
    }
    class RateLimitPolicy {
        <<enum>>
        FIXED_WINDOW
        SLIDING_WINDOW
        TOKEN_BUCKET
    }
    class RateLimitScope {
        <<enum>>
        GLOBAL
        PER_TOOL
        PER_CLIENT
        PER_TOOL_CLIENT
        PER_IDENTITY
    }
    class ToolOnlyRateLimitKeyResolver
    RateLimitGuard --> RateLimiterStore
    RateLimitGuard --> RateLimitKeyResolver
    RateLimitKeyResolver <|.. ToolOnlyRateLimitKeyResolver
    RateLimitGuard ..> RateLimit : reads via reflection
    RateLimit *-- RateLimitConfig
    RateLimitConfig --> RateLimitPolicy
    RateLimitConfig --> RateLimitScope
    RateLimitGuard ..> RateLimitStatus : returns
    RateLimitGuard ..> RateLimitContext : consumes
```

See [Rate limiting](rate-limiting.md) for how the precedence chain is used.

## Request lifecycle

`McpServer::handle()` for one request:

```mermaid
sequenceDiagram
    autonumber
    participant App
    participant MS as McpServer
    participant MP as McpProtocol
    participant T as Transport
    participant RPC as JsonRpc\Server
    participant C as PSR-11 container
    participant P as Procedure (e.g. ToolsProcedure)
    participant R as Your container

    App->>MS: handle(Server)
    MS->>MP: init(Server, streaming)
    Note right of MP: Only the first time for this server name/version:<br/>add MCP_VERSION, register methods, capabilities
    MS->>T: validateInput()
    MS->>T: read()
    T-->>MS: Request
    MS->>T: validatePreExecution(Request)
    MS->>MS: check the protocol version
    alt validation or read failed
        MS->>MS: writeErrorResponse(exception)
        MS->>T: validatePostExecution(error response)
        MS->>T: write(error response)
        MS-->>App: Response (error)
    else
        MS->>RPC: execute(Request)
        RPC->>MP: get("tools/call")
        MP->>C: get(ToolsProcedure::class)
        C-->>MP: instance
        RPC->>P: call(name, arguments, …, _meta)
        P->>R: get(name) / list() / read(uri) …
        R-->>P: tool / data
        P-->>RPC: Result (or throws ErrorException)
        RPC-->>MS: Response
        Note over MS,T: For subscriptions/listen, MS opens the Subscription<br/>and calls stream() instead of the steps below.<br/>For a tool that has reported progress, it calls sendProgress()
        MS->>T: validatePostExecution(Response)
        opt dev mode and error
            MS->>MS: attach the exception as error data
        end
        opt not a notification
            MS->>T: write(Response)
        end
        MS-->>App: Response
    end
```

Where each failure is handled:

| Stage | Failure | Handled by | Response |
|-------|---------|------------|----------|
| `validateInput()` / `read()` / `validatePreExecution()` | `ProcedureException` or `ErrorException` | `McpServer::writeErrorResponse()` | Error with the exception's code. The id is the request's id, or `0` if no request was read. |
| `read()` | `InputReadFailedException` | `McpServer` | `-32700 Parse error` |
| `read()` | `InvalidRequestException` | `McpServer` | `-32600 Invalid Request` |
| After `validatePreExecution()` | `UnsupportedProtocolVersionError` | `McpServer` | `-32022` with the supported versions |
| `read()` | `EndOfInputException` | propagates to `serve()` | – (the loop ends) |
| Inside a procedure | `ErrorException` (usually a `DeliberateErrorException`) | `JsonRpc\Server` | Error with that code, message and data |
| Calling a procedure | A parameter is missing, unknown or has the wrong type | `McpServer` | `-32602` with a `reason` |
| Inside a procedure | Any other `Throwable` | `JsonRpc\Server` | `-32603` with `{method, params}` |
| `write()` | `OutputWriteFailedException` | propagates to the caller | – |

## Protocol initialisation

`McpProtocol::init()` runs at the start of **every** `handle()` call. It does the actual work
only when the server's name or version differs from the one it was last initialised
with, so a long-running process registers its methods once.

```mermaid
flowchart TD
    I["init(Server)"] --> Q{"Same name and version<br/>as the current server?"}
    Q -- yes --> Done[No-op]
    Q -- no --> S["setServer(Server)<br/>addSupportedVersion(MCP_VERSION)"]
    S --> L["For each procedure group (null groups are skipped):"]
    L --> A{ServerAware?}
    A -- yes --> A1["group.setServer(server)"] --> B
    A -- no --> B{McpPrimitive?}
    B -- yes --> B1["server.addCapability(group.name(), group.capabilities()<br/>+ listChanged / subscribe if subscriptions are available)"] --> C
    B -- no --> C["for each name, [class, method] in getProceduresMap():<br/>add(name, [class, method])"]
```

## The stdio serve loop

```mermaid
stateDiagram-v2
    [*] --> Reading
    Reading --> Executing: a non-blank line was parsed
    Reading --> Responding: invalid JSON, batch or missing _meta (error response)
    Executing --> Responding: request
    Executing --> Reading: notification (nothing written)
    Responding --> Reading: write OK
    Responding --> [*]: OutputWriteFailedException (propagates)
    Reading --> [*]: EOF (EndOfInputException, clean return)
```

## Design decisions

**Stateless, self-describing requests.** The `2026-07-28` revision has no `initialize`
handshake and no session. Each request carries its protocol version and client
capabilities in `_meta`. The library therefore keeps no per-client state, which makes the
HTTP transport easy to scale horizontally.

**Procedures resolved by class name.** Methods are registered as `[Class::class, 'method']`
and resolved through PSR-11, so procedure groups can be lazy, framework-managed services.
The cost: the container must return the same instances that were passed to
`McpProtocol`, because those are the instances that receive the `Server`.

**Errors from called code are not trusted.** Every procedure separates errors it
*composed* (`Exception\DeliberateErrorException`, `@internal`) from errors that only passed
through it. Only the first kind keeps its message and data. This is what keeps
credentials, DSNs and paths away from untrusted clients. See [Error handling](error-handling.md).

**Logging that clients cannot flood.** Failures a client can trigger at will are only
logged to a configured PSR-3 logger, never to `error_log()`. Only faults that no client
can cause on purpose use the `error_log()` fallback.

**Progress through a fiber.** An HTTP response is sent after `handle()` has returned, but a tool
reports progress while it runs. Such a tool therefore runs in a `Fiber`, which is paused at every
report and goes on when the response body is read. Only tools that implement `RequireProgress` do,
and only if the client asked for progress: in a fiber, code that waits through an event loop does
not work.

**Zero-cost optional features.** With no `RateLimitGuard`, the rate-limit code is skipped
completely, and `has()` is not even called. Procedure groups passed as `null` are not
registered.

**Defence against forged `_meta`.** The `com.alcedo-rml/` namespace belongs to the library,
and entries under it that a primitive contributes are removed.

**Self-validating value objects.** Models validate in their constructors and are
mostly `readonly`, so an invalid value object cannot exist.

**Rate limiting without identity.** The library does not authenticate anyone, so it does
not pretend to know who the caller is. Your `RateLimitKeyResolver` brings the identity.
`RateLimitContext::forUnknownTool()` makes it impossible to get a fresh counter by
sending made-up tool names.

For the detailed `tools/call` pipeline, see [`tools/call` internals](tools-call-internals.md).
