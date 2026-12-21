# `tools/call` internals

`ToolsProcedure::call()` is the most involved procedure in the library. Tools run
untrusted input through your code, so this method decides in detail **what the
client may see**, **what goes to the log**, and **what is counted against a rate limit**.
This document follows it step by step. It is written for maintainers and for anyone
debugging an unexpected response.

Source: `src/Procedures/ToolsProcedure.php`.

## Pipeline

```mermaid
flowchart TD
    START(["call(name, arguments, requestState, inputResponses, _meta)"]) --> META["meta = server.meta()"]
    META --> GET["tool = toolsContainer.get(name)"]
    GET -- throws --> RF[[Resolution failure<br/>see below]]
    GET -- ok --> WIRE["wireMultiRoundTripRequest(toolObject)<br/>MultiRoundTripRequest: setInputResponses, setRequestState<br/>RequireMeta: setMeta"]
    WIRE --> RL["enforceRateLimit(tool, toolExists = true)"]
    RL -- denied --> E029["-31029 RATE_LIMITED"]
    RL -- limiter failure --> E603a["-32603 (logged)"]
    RL -- allowed --> HD{"HTTP only: Mcp-Param-* headers<br/>match the arguments?"}
    HD -- no --> EHD["-32020"]
    HD -- yes --> PRE["preToolExecution:<br/>SchemaAwareClass? validate arguments against getInputSchema()"]
    PRE -- invalid --> E602["-32602 + validation_message"]
    PRE --> INV{"isInvokablePrimitive(tool)?"}
    INV -- yes --> RUN["content = tool(...arguments)"]
    INV -- no --> STATIC["content = tool (static content)"]
    RUN -- ToolExecutionException --> ISERR1["result isError: true, the exception message"]
    RUN -- other Exception --> ISERR2["result isError: true, generic message (warning)"]
    RUN -- Error: argument binding --> E602b["-32602 'arguments do not match' (info)"]
    RUN -- other Error --> E603b["-32603 (error)"]
    RUN --> RES{"content instanceof Result?"}
    STATIC --> RES
    RES -- yes --> CAP{"asks for input the client<br/>cannot give?"}
    CAP -- yes --> E021["-32021 + requiredCapabilities (info)"]
    CAP -- no --> RAW([Return content as is])
    RES -- no --> PREP["prepareContent: ContentBlock / text / JSON text"]
    PREP --> POST["postToolExecution:<br/>SchemaAwareClass? validate against getOutputSchema()<br/>ProvideMeta? merge getMeta() without reserved keys"]
    POST -- output invalid --> E603c["-32603 (error)"]
    POST --> OK(["Tool result: content, structuredContent?, isError: false, _meta"])
```

### Step by step

1. **Resolve.** `get($name)` runs inside its own `try`, so a failure there is classified
   as a *resolution* failure (see below), not a hook failure.
2. **Wire state.** If the resolved object implements `MultiRoundTripRequest` or
   `RequireMeta`, it receives `requestState`, `inputResponses` and `_meta`. This happens
   **before** the rate-limit check, so a `SelfRateLimited` or `ProvideRateLimit` tool can
   inspect its own continuation state. As a side effect, a shared instance keeps the state
   of a call that is then denied.
3. **Rate limit.** `RateLimitGuard::check()` is called with the tool object, or with its
   class for a static callable. If the call is allowed, `com.alcedo-rml/rateLimit` is
   written into `meta`. See [Rate limiting](rate-limiting.md).
4. **Headers.** Over HTTP, the transport compares the `Mcp-Param-*` headers with the arguments
   whose schema has `x-mcp-header`. The schema comes from `ToolsContainer::list()`, or from
   `getInputSchema()` for a tool that is not listed. A mismatch gives `-32020`, and the call has
   counted against the rate limit.
5. **Validate the input.** This happens only when the object is a `SchemaAwareClass`. The
   static `getInputSchema()` is called. An exception from the getter itself, or a schema that
   cannot be used, is a server fault (`-32603`, `error_log` fallback). The output schema is
   looked at here too, so that a tool does not run in vain. Arguments that fail validation are the client's
   fault (`-32602`, with the message).
6. **Invoke.** A value that can be run is called with **named** arguments. Anything else is
   static content. See [Tools](tools.md#what-get-may-return). An object that implements
   `RequireProgress` is cloned first, so that two calls cannot mix up their state. If the
   request has a `progressToken` and the transport can send progress, this step and the next ones
   run in a fiber. At the first report, `call()` returns a `ToolRun`, and the transport lets the tool go on from there. Failures are classified the same way, by
   `failedCall()`, but reach the client as the last message of the stream. If the tool ends
   without a report, nothing is different.
7. **Body exceptions** are classified right where the tool is invoked (diagram above).
   An `Error` counts as *argument binding* only if PHP raised it while binding the
   arguments at this call site: an unknown named parameter, too few arguments, or a
   wrong argument type on entry to the tool's own function. An `Error` from deeper in
   the tool is an internal error.
8. **Result shaping.**
   - A `Result` is returned **as is**. It gets no `_meta` merge and no output validation. Only
     its input requests are checked against the client's capabilities.
   - A `ContentBlock` is used as the content.
   - An array, or an object that is not a block, becomes `TextContent(json_encode(value))`
     plus `structuredContent`.
   - A scalar becomes `TextContent(value)`.
9. **Post-processing.** The output schema is checked against the structured value or the
   content block's parameters. Then `ProvideMeta::getMeta()` is merged with
   `$meta += withoutReservedMetaKeys(...)`, so the keys already present win.

## Resolution failures

When `get()` throws, the library has to tell three cases apart: a **made-up name** (any
client can send one), a **registered tool that could not be built** (a real server
fault), and an **error the container chose deliberately**. PSR-11's `has()` is the
authoritative answer to "is this name registered?". It is asked through
`toolExistsSafely()`, which treats a `has()` that throws as "not registered".

```mermaid
flowchart TD
    F["get(name) threw $exception"] --> G{"RateLimitGuard configured?"}
    G -- yes --> H["toolExists = has(name)<br/>enforceRateLimit(null, toolExists)"]
    H -- RATE_LIMITED --> DENY["-31029 (denial wins: anti-probing)"]
    H -- limiter failure --> IGN["ignored: report the real resolution error"]
    H -- allowed --> CLS
    IGN --> CLS
    G -- no --> CLS{"Type of $exception"}

    CLS -- "ContainerException / ValidationException<br/>(not an ErrorException)" --> REG{"Registered?<br/>(NotFound with no guard: assumed no,<br/>so no extra has() call)"}
    REG -- yes --> I603["-32603 'could not be built'<br/>(error_log fallback)"]
    REG -- no --> NEXT

    CLS -- "ErrorException (not Deliberate)" --> REG2{"Registered?"}
    REG2 -- yes --> SAN["Code kept, message sanitized<br/>(configured logger, error)"]
    REG2 -- no --> NEXT

    CLS -- "other Exception<br/>(not ToolExecution / Validation / Container / Error)" --> REG3{"Registered?"}
    REG3 -- yes --> L1["-32603, logged with error_log fallback"]
    REG3 -- no --> L2["-32603, configured logger only"]

    NEXT["rethrow to the outer catch chain"] --> OUT{"Outer catch"}
    OUT -- NotFound / ContainerException --> E601["-32601 Method not found<br/>data: tool, arguments (info)"]
    OUT -- ToolExecutionException --> TE["isError result, the exception message"]
    OUT -- ErrorException --> SAN2["Code kept, message sanitized (warning)"]
    OUT -- ValidationException --> V602["-32602, no message (warning)"]
    OUT -- Error --> E603e["-32603<br/>error_log fallback only for a registered tool"]
```

Why it is this detailed:

- **Anti-probing.** Unknown names still use up the server-default budget, against a fixed
  `unknown-tool` key. So sending random names is not free, and it does not create new
  counters.
- **No log flooding.** A failure that a made-up name can produce only goes to a
  *configured* logger. The `error_log()` fallback is kept for faults that a client cannot
  cause on purpose.
- **Zero overhead.** With no guard configured, a plain miss (`NotFoundExceptionInterface`)
  costs no extra `has()` call. The trade-off is that a registered tool whose own
  dependency is missing, which PSR-11 containers also report as NotFound, shows up as
  `Method not found` in that configuration.

## The outer catch chain

After resolution, any exception that escapes, for example from a hook, `getMeta()` or the
rate-limit hooks of the tool, reaches these handlers in order:

| Order | Catch | Response | Log |
|-------|-------|----------|-----|
| 1 | `DeliberateErrorException` | As composed by the library | – (already logged) |
| 2 | `ToolExecutionException` | `isError` result, the exception message | – |
| 3 | `ErrorException` | Code kept and sanitized; `RATE_LIMITED` keeps its integer retry hints | warning (debug for `RATE_LIMITED`) |
| 4 | `ValidationException` | `-32602`, data `{tool}` | warning |
| 5 | `Error` | `-32603`, data `{tool}` | error (`error_log` only for a registered tool that failed to resolve) |
| 6 | `ContainerExceptionInterface` | Resolved: `isError` with the generic message. Not resolved: `-32601` | warning or info |
| 7 | `Exception` | `isError` with the generic message | warning |

## Sanitising an `ErrorException`

`SanitizesCalledCodeErrorsTrait::sanitizeCalledCodeError()`:

```mermaid
flowchart LR
    E[ErrorException from called code] --> R{RATE_LIMITED?}
    R -- yes --> RL["Message: 'Rate limit exceeded for tool …'<br/>data: tool + integer limit / retryAfterSeconds / resetAt"]
    R -- no --> A["Replace a reserved code that must not be sent<br/>(McpErrorCodes::toAllowedCode())"]
    A --> S{"Code in the server range<br/>-32000…-32099?"}
    S -- yes --> SC["That code + the generic server-error message; data: tool"]
    S -- no --> STD{"A standard JSON-RPC code?"}
    STD -- yes --> KEEP["That code + its standard message"]
    STD -- no --> INT["-32603 Internal error"]
```

The original exception is always kept as `previous` on the server side and passed to the
logger. The JSON-RPC server never serializes `previous`.

## Logging matrix

| Event | Level | Destination |
|-------|-------|-------------|
| Rate-limit store, key resolver or guard failure | error | logger, else `error_log()` |
| The tool's own rate-limit hook failed | error | logger only |
| A registered tool could not be built (container or validation exception) | error | logger, else `error_log()` |
| An `ErrorException` while building a registered tool | error | logger only |
| A non-standard exception from `get()`, registered tool | error | logger, else `error_log()` |
| A non-standard exception from `get()`, unknown name | error | logger only |
| A tool schema getter failed | error | logger, else `error_log()` |
| The tool body threw an `Exception` | warning | logger only |
| The tool body threw an `Error` that is not argument binding | error | logger only |
| The arguments did not bind | info | logger only |
| The output did not match the output schema, or `getMeta()` failed validation | error | logger only |
| Tool not found | info | logger only |
| A hook or contract method failed | warning | logger only |

When `error_log()` is used, the whole entry is escaped onto one line
(`addcslashes(…, "\0..\37\177\\")`), so a client-supplied tool name cannot forge
log lines.
