# Error handling & logging

The library follows one rule: **an error message or error data reaches the client only
if the library wrote it itself.** Anything raised by code the library *calls* (your
containers, tools, hooks, stores and their dependencies) can contain internal details
such as a DSN, a file path, an internal URL or credentials. So for those errors, only
the **error code** is passed on. The message and data are replaced by safe values, and
the original exception goes to your PSR-3 logger.

- [Error codes](#error-codes)
- [Protocol errors vs. tool errors](#protocol-errors-vs-tool-errors)
- [How exceptions from your code are translated](#how-exceptions-from-your-code-are-translated)
- [Logging](#logging)
- [Development mode](#development-mode)

## Error codes

Standard JSON-RPC 2.0 codes (`JsonRpc\DTO\ErrorCodes`):

| Code | Name | Typical cause |
|------|------|---------------|
| `-32700` | Parse error | The body is not valid JSON |
| `-32600` | Invalid request | A message that is JSON but not a valid request (data: `{"reason": …}`), a batch, or an HTTP validation failure (Origin, method, content type) |
| `-32601` | Method not found | An unknown JSON-RPC method, or an unknown tool name |
| `-32602` | Invalid params | `_meta` is missing or not an object, a parameter is missing, unknown or has the wrong type, arguments fail the schema, a missing resource, an unknown prompt, a missing prompt argument, a `ValidationException` |
| `-32603` | Internal error | A server-side fault, a tool schema that is invalid or in an unsupported dialect (data: `validation_message`), an input request MCP does not define, or a result that cannot be encoded as JSON. The details are only in the log |

MCP-specific codes (`McpErrorCodes`):

| Code | Case | Raised when |
|------|------|-------------|
| `-32020` | `HEADER_MISMATCH` | An HTTP MCP header is missing, malformed or does not match the body. Over HTTP the status is `400` |
| `-32021` | `MISSING_REQUIRED_CLIENT_CAPABILITY` | A tool, prompt or resources container asked for input that the client did not declare support for. The data lists `requiredCapabilities`. Over HTTP the status is `400`. See [What the client can do](multi-round-trip.md#what-the-client-can-do) |
| `-32022` | `UNSUPPORTED_PROTOCOL` | A request of any method asked for a protocol version the server does not support. Nothing of your code has run. The data lists `supported` and `requested`. Over HTTP the status is `400`. |
| `-31029` | `RATE_LIMITED` | A `tools/call` was denied by the rate limiter. Defined by this library, not by MCP |

### Reserved codes

JSON-RPC reserves the codes from `-32768` to `-32000`, and MCP forbids sending those it does
not define. If your code throws an `ErrorException` or `ProcedureException` with such a code,
the client gets another one:

| Your code | Sent |
|-----------|------|
| A code from the tables above | Unchanged |
| `-32000` to `-32019` | Unchanged, but MCP advises against new uses |
| `-32002` (resource not found in earlier MCP versions) | `-32602` |
| Any other reserved code, e.g. `-32050` | `-32603` |

Use a code outside the reserved range for your own errors. Only custom procedures and
transports can send one: an error from a container, tool or provider is translated as
described [below](#how-exceptions-from-your-code-are-translated).

## Protocol errors vs. tool errors

MCP distinguishes two kinds of failure in `tools/call`:

- **Tool errors** are part of a *successful* response: `result.isError: true`. The
  model sees them and can react, for example by retrying with other arguments. Throw
  `Exception\ToolExecutionException` to produce one with your own message.
- **Protocol errors** are JSON-RPC `error` responses. They mean the request itself could
  not be handled: an unknown tool, invalid arguments, a rate limit or a server fault.

```jsonc
// tool error
{"result":{"resultType":"complete","content":[{"type":"text","text":"Negative numbers are not supported"}],"isError":true}}
// protocol error
{"error":{"code":-32602,"message":"Invalid params","data":{"tool":"add","validation_message":"Value at \"a\" must be of type \"integer\""}}}
```

## How exceptions from your code are translated

| Your code throws | Client receives | Message shown? |
|------------------|-----------------|----------------|
| `ToolExecutionException` (tools) | Tool error, `isError: true` | ✅ yours |
| Any other `Exception` from a **tool body** | Tool error with *"The tool failed to complete the request."* | ❌ |
| A PHP `Error` from a tool body | `-32603` | ❌ |
| An `Error` from binding the arguments to the tool's parameters | `-32602` *"The arguments do not match the tool's parameters"* | library text |
| `ValidationException` (containers, hooks, providers) | `-32602` | ❌ |
| `ValidationException` from `ProvideCacheHints::getCacheHints()` | `-32603`, because the hints are the server's own decision | ❌ |
| `InvalidInputRequestsException` from a prompt or resources container | `-32603`, because the client did not choose the input requests | ❌ |
| `MissingPromptArgumentException` for a declared, missing argument | `-32602` *"Argument "x" is required."* | library text |
| `JsonRpc\Exception\ErrorException` with a standard code | That code, with its standard message | ❌ |
| `ResourceNotFoundException` from `ResourcesContainer::read()` | `-32602` *"Resource not found"*, data `{"uri": …}` | library text |
| `ErrorException` with a code from `-32000` to `-32099` | That code, or its replacement if it is [reserved](#reserved-codes) | ❌ (generic message) |
| `ErrorException` with `MISSING_REQUIRED_CLIENT_CAPABILITY` | That code, with the names in the `requiredCapabilities` of its data. Without any, `-32603` | library text |
| `ErrorException` with `RATE_LIMITED` | That code. It keeps its integer `limit`, `retryAfterSeconds` and `resetAt` | library text |
| `ErrorException` with any other code | `-32603` | ❌ |
| PSR-11 `NotFoundExceptionInterface` from `ToolsContainer::get()` | `-32601` | ❌ |
| Your result fails its own output schema, or a container returns invalid contents | `-32603` | ❌ |

The `data` of a translated error contains only identifiers composed by the library, such
as `{"tool": "name"}`, `{"prompt": "name"}`, `{"uri": "…"}` or `{"cursor": "…"}`.

The same translation applies to the `list()` (and `listTemplates()`) methods of the tools,
prompts and resources containers. There the data is the cursor the client sent,
`{"cursor": "…"}`. A `ValidationException` there usually means a cursor the container cannot
decode, so it is logged at `info`. `tools/list` rejects a malformed cursor itself, with the
same `-32602` error, without calling the container or logging.

`tools/list` also calls `list()` for the next page, to learn whether there is one. What that
second call throws is neither sent nor logged. The client gets the current page with a
`nextCursor`, and the error is handled as above if the client asks for the next page.

> To send a specific JSON-RPC code, throw an `ErrorException` with that code, for example
> `new ErrorException('…', ErrorCodes::INVALID_PARAMS->value)`. Do not count on the
> message reaching the client.

## Logging

Pass a PSR-3 logger to the procedure groups and to the transport:

```php
$tools     = new ToolsProcedure($toolsContainer, $guard, $logger);
$prompts   = new PromptsProcedure($promptsContainer, $logger);
$resources = new ResourcesProcedure($resourcesContainer, $logger);
$complete  = new CompletionProcedure($completionProvider, $logger);
$transport = new HttpTransport($request, $response, $logger);
```

Each entry has a short message that the client cannot influence, identifying context
(`tool`, `prompt`, `uri` or `cursor`), and the original exception under `exception`. Log levels:

| Level | Events |
|-------|--------|
| `debug` | Rate-limit denials, including a `RATE_LIMITED` raised by your own code |
| `info` | Unknown tool, arguments that do not bind, resource not found, `ValidationException` from called code |
| `warning` | An exception from a tool body, a hook failure, an `ErrorException` from called code |
| `error` | A PHP `Error` in a tool, a failed output schema, a registered tool that cannot be built, invalid caching hints from `getCacheHints()`, a store or key-resolver failure |

**Without a logger** almost nothing is recorded, on purpose. A client could trigger
those failures as often as it likes, so they must not end up in a shared log
unthrottled. Only failures a client **cannot** trigger at will fall back to PHP's
`error_log()`, escaped onto a single line:

- a registered tool that cannot be built, or cannot be resolved because of an `Error`,
- a failure of the rate-limit store, the key resolver or the guard,
- a tool schema that cannot be built.

A logger that itself throws never changes the response the client gets.

## Development mode

```php
$mcp = (new McpServer($protocol, new RequestFactory()))->inDevMode();
```

In development mode, every error response includes the original exception as its
`data`. Use it only on your own machine, **never in production**: it defeats all of the
protection described above.
