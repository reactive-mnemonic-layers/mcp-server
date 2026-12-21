# Transports

A transport reads JSON-RPC messages from a channel, validates them and writes the
responses. The library ships two transports and lets you write your own.

| | `StdioTransport` | `HttpTransport` |
|---|---|---|
| Channel | stdin / stdout streams | A PSR-7 request and response |
| Lifetime | Many messages; use `McpServer::serve()` | One message; use `McpServer::handle()` |
| Framing | One JSON message per line (`\n`) | One JSON message per POST body |
| [Subscriptions](subscriptions.md) | Notifications are sent between the responses | The response is a stream of Server-Sent Events |
| Batches | Rejected | Rejected |
| Extra validation | Readable input stream | Origin, method, Content-Type, Accept, MCP headers |

Both transports require every request (but not a `notifications/*` message) to carry `_meta` with
`io.modelcontextprotocol/protocolVersion` and
`io.modelcontextprotocol/clientCapabilities` (checked in `BaseTransport`). Otherwise the
client gets `-32602 Invalid params`:

```json
{"code":-32602,"message":"Invalid params","data":{"reason":"Request must has \"_meta\" parameter","params":[]}}
```

## stdio

```php
use Alcedo\Rml\McpServer\Transport\StdioTransport;

$mcp->withTransport(new StdioTransport(STDIN, STDOUT, $logger))->serve($server);
```

- Blank lines are skipped.
- Malformed JSON returns `-32700 Parse error` (with `id: 0`), and the loop **continues**.
- JSON that is not a valid request, such as `42` or a string as `params`, returns
  `-32600 Invalid Request` with the message's `id` (or `0` if it has none), and the loop
  continues.
- A response that cannot be encoded as JSON is replaced by `-32603 Internal error`.
- End of input (the client closed stdin) throws `EndOfInputException` inside the
  transport. `serve()` catches it and returns normally, which is the clean way to shut
  down. Open subscriptions are ended first.
- A failure to **write** (`OutputWriteFailedException`) is *not* caught. It ends the loop,
  because every later write would fail as well.
- Notifications (messages without an `id`) never get a response, not even when they are
  invalid. `notifications/cancelled` ends an open [subscription](subscriptions.md#over-stdio).
  For any other request it is ignored, because requests run one at a time.

> Never write logs or debug output to stdout. Use stderr or a file.

PHP itself prints warnings and errors to stdout when `display_errors` is on. They corrupt
the protocol stream and show file paths to the client, so send them to stderr at the top
of your script:

```php
ini_set('display_errors', 'stderr');
```

Errors raised before that line runs, such as a syntax error in the script itself, still
follow `php.ini`. To cover them too, start the server with
`php -d display_errors=stderr server.php`.

## Streamable HTTP

```php
use Alcedo\Rml\McpServer\Transport\HttpTransport;

$transport = new HttpTransport($psrRequest, $psrResponse, $logger /*, $validators, $keepAliveMs */);
$rpcResponse = $mcp->withTransport($transport)->handle($server);
$psrResponse = $transport->getOutput();     // always read the response back from the transport
```

The transport replaces the PSR-7 response when it sets a status (PSR-7 objects cannot be
changed), so **always emit `$transport->getOutput()`**, not the response you passed in.
The transport reads the headers from the PSR-7 request. When you build the request
yourself from the PHP globals, copy the headers onto it (see
[Getting started](getting-started.md#step-6b-run-over-http)).

### Request validation

```mermaid
flowchart TD
    R[POST /mcp] --> O{Origin allowed?}
    O -- no --> E403[403 · -32600]
    O -- yes --> M{Method is POST?}
    M -- no --> E405[405 · -32600]
    M -- yes --> CT{"Content-Type is<br/>application/json?"}
    CT -- missing --> E400a[400 · -32600]
    CT -- other --> E415[415 · -32600]
    CT -- yes --> AC{"Accept allows<br/>application/json?"}
    AC -- no --> E406[406 · -32600]
    AC -- yes --> J{Valid JSON,<br/>single message?}
    J -- bad JSON --> E700[400 · -32700 Parse error]
    J -- not a request --> E400c[400 · -32600]
    J -- batch --> E400b[400 · batch rejected]
    J -- yes --> META{"_meta has protocolVersion<br/>and clientCapabilities?"}
    META -- no --> E602[400 · -32602]
    META -- yes --> H{"MCP-Protocol-Version, Mcp-Method<br/>(and Mcp-Name) match the body?"}
    H -- no --> E020[400 · -32020 Header mismatch]
    H -- yes --> V{Protocol version supported?}
    V -- no --> E022[400 · -32022]
    V -- yes --> P{"tools/call: Mcp-Param-* headers<br/>match the arguments?"}
    P -- no --> E020b[400 · -32020 Header mismatch]
    P -- yes --> RUN[Run the procedure]
```

The four input validators (`Transport\Validation\*`) run in this order by default:

| Validator | Rule | Failure |
|-----------|------|---------|
| `OriginHeaderValidator(array $allowedOrigins = [])` | No `Origin` header: allowed. If the allow-list is empty, only `localhost`, `127.0.0.1` and `[::1]` are allowed, with the host and port of `Host`. Otherwise the origin must be on the list exactly. See [Browser origins](#browser-origins). | `403` |
| `HttpMethodValidator(array $allowedMethods = ['POST'])` | The request method must be allowed | `405` |
| `ContentTypeValidator(array $supported = ['application/json'])` | `Content-Type` must be present and its media type supported (parameters such as `charset` are ignored) | `400` when missing, `415` when unsupported |
| `AcceptHeaderValidator(array $supported = ['application/json'])` | An empty `Accept`, `*/*`, or a header that contains a supported type passes | `406` |

After the body has been read, the MCP headers are checked against it:

| Header | Must equal | Required for |
|--------|-----------|--------------|
| `MCP-Protocol-Version` | `params._meta["io.modelcontextprotocol/protocolVersion"]` | every request |
| `Mcp-Method` | `method` | every request |
| `Mcp-Name` | `params.name`, or `params.uri` | `tools/call`, `prompts/get`, `resources/read` |
| `Mcp-Param-{name}` | The argument whose schema has `x-mcp-header: {name}` (see [Tools](tools.md#repeating-arguments-in-http-headers)) | `tools/call`, unless the argument is absent or `null` |

`Mcp-Name` and `Mcp-Param-*` can only hold printable ASCII. The client must send any other
text, and text that starts or ends with a space, as `=?base64?{Base64 of the UTF-8 text}?=`.
The transport decodes it before it compares. A value that is not encoded although it must be,
or not encoded correctly, gives `-32020`:

```http
Mcp-Name: =?base64?0YLRitGA0YHQuA==?=
```

#### Repeated headers

If a client sends `Mcp-Name` or an `Mcp-Param-*` header twice, a gateway may read only one of the
values. The transport answers `-32020` if the PSR-7 request has both values apart. Many setups join
them to `a, b` before that, such as `getallheaders()`, web servers and PHP itself. The transport
cannot tell that from one value with a comma. If a gateway of yours routes or authorizes by these
headers, let it reject requests that repeat them.

#### Browser origins

Browsers send an `Origin` header, most other MCP clients do not. By default, the only pages that
can use the server are those it serves itself on the same machine, such as
`http://localhost:8080`. Every other origin gets `403`, **also the server's own public domain**.

The reason is DNS rebinding: a malicious website makes its domain point to `127.0.0.1`, and the
visitor's browser then sends its requests to a server on the visitor's machine. `Origin` and
`Host` both have the attacker's domain, so that they are equal proves nothing.

If browsers use your server, list the origins of those pages exactly as the browser sends them:
scheme, host, and the port unless it is the default one, without a slash at the end. A list
replaces the default, so add the `localhost` origins you still need.

For a page on another origin than the server, that is not enough. The browser first asks for
permission with an `OPTIONS` request (CORS), which the library does not answer. Your application
or web server has to answer it, and has to send the `Access-Control-Allow-*` headers.

The check relies on the browser to send `Origin`, as current browsers do with every `POST`. A
request without it is accepted, because most MCP clients send none. So it does not replace
authentication, and a server for local use should only listen on `127.0.0.1`.

#### Custom validators

Pass your own validator list to allow browser origins or more methods. **Passing a list
replaces the default list**, so include every validator you want. Without an
`OriginHeaderValidator`, nothing stops DNS rebinding:

```php
use Alcedo\Rml\McpServer\Transport\Validation\{AcceptHeaderValidator, ContentTypeValidator, HttpMethodValidator, OriginHeaderValidator};

$transport = new HttpTransport($request, $response, $logger, [
    new OriginHeaderValidator(['https://app.example.com']),
    new HttpMethodValidator(),
    new ContentTypeValidator(),
    new AcceptHeaderValidator(['application/json', 'text/event-stream']),
]);
```

You can add validators of your own, such as an authentication check, by implementing
`Transport\Validation\RequestValidatorInterface` and throwing a
`ProcedureException` subclass with the HTTP status you want:

```php
use Alcedo\Rml\McpServer\Exception\ProcedureException;
use Alcedo\Rml\McpServer\Transport\Validation\RequestValidatorInterface;
use Psr\Http\Message\RequestInterface;

final class BearerTokenValidator implements RequestValidatorInterface
{
    public function __construct(private readonly TokenVerifier $tokens) {}

    public function validate(RequestInterface $request): void
    {
        $header = $request->getHeaderLine('Authorization');
        if (!str_starts_with($header, 'Bearer ') || !$this->tokens->verify(substr($header, 7))) {
            throw new ProcedureException('Unauthorized', -32600, [], 401);
        }
    }
}
```

### HTTP status codes

| Situation | Status |
|-----------|--------|
| Success | `200` |
| A notification (the message had no `id`) | `202`, empty body |
| A notification that was rejected, e.g. malformed or with headers that do not match | The status of the failure, normally `400`, empty body |
| A validation failure (`ProcedureException`) | The exception's status: `400`, `403`, `405`, `406` or `415` |
| The body is not valid JSON (`-32700`) | `400` |
| `_meta`, or the protocol version or client capabilities in it, is missing (`-32602`) | `400` |
| `_meta` is not an object, or the protocol version is not a string (`-32602`) | `400` |
| `Method not found` (`-32601`), including an unknown tool name | `404` |
| `Unsupported protocol version` (`-32022`), for any method | `400` |
| `Header mismatch` (`-32020`) | `400` |
| A client capability is missing (`-32021`) | `400` |
| Any other JSON-RPC error, raised while running the method (e.g. `-32602` for invalid tool arguments) | `200`, with the error in the body |

### Example exchange

```http
POST /mcp HTTP/1.1
Content-Type: application/json
Accept: application/json
MCP-Protocol-Version: 2026-07-28
Mcp-Method: prompts/get
Mcp-Name: summarize

{"jsonrpc":"2.0","id":1,"method":"prompts/get","params":{"name":"summarize","arguments":{"text":"Hi"},"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}
```

```http
HTTP/1.1 200 OK
Content-Type: application/json

{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"default","version":"1.0.0"}},"messages":[{"role":"user","content":{"type":"text","text":"Summarize the following text: Hi"}}],"description":"Summarizes a piece of text"}}
```

When the headers do not match the body:

```http
HTTP/1.1 400 Bad Request

{"jsonrpc":"2.0","id":1,"error":{"code":-32020,"message":"Header mismatch: Mcp-Method header value \"tools/list\" does not match body value \"prompts/get\".","data":{"header":"Mcp-Method","headerValue":"tools/list","bodyValue":"prompts/get"}}}
```

> Only `subscriptions/listen`, and tools that [report progress](tools.md#reporting-progress), are
> answered with an event stream (SSE). Every other response is a single JSON body. See
> [Subscriptions](subscriptions.md#over-http) for how to emit the stream from your code.

## Several requests in one process

Some PHP servers handle many requests at once in one process, for example with Swoole, Revolt or
Amp. When the code of one request waits, another request runs meanwhile. **The library does not
support this while `handle()` runs:** call `handle()` for the next request only after it has
returned for the last one.

The reason is that the procedures, and the tools, prompts and resources container that your
containers return, get the data of a request as state. If `handle()` is still running for one
client when it starts for another, the first call can go on with the `_meta`, the request state or
the input responses of the second client.

- PHP-FPM, `php -S` and stdio are not affected: each process handles one request at a time.
- Several **response bodies** may be open at the same time. You can call `handle()` while an event
  stream of an earlier request is still being read. A tool that
  [reports progress](tools.md#reporting-progress) is then paused while the next call runs, so it
  must not hold anything open that the calls share, see there.
- To overlap `handle()` calls anyway, give every request its own objects: the `McpServer`, the
  `McpProtocol`, the procedures, and the tools, prompts and resources container.

## Writing a custom transport

Implement `Contract\Transport`, or extend `Transport\BaseTransport`, which already
checks `_meta` and gives you `log()`, `createRequest()` (builds a request from decoded JSON,
rejecting malformed messages) and `encodeResponse()`:

```php
interface Transport
{
    public function validateInput(): void;                                         // 1. before reading
    public function read(): Request|BatchRequest;                                  // 2. parse one message
    public function validatePreExecution(Request|BatchRequest $request): void;     // 3. before running
    public function validatePostExecution(Response|BatchResponse $response): void; // 4. after running (e.g. set a status)
    public function write(Response|BatchResponse $response): int;                  // 5. send (skipped for notifications)
}
```

To support subscriptions, implement `Contract\StreamingTransport` as well. It adds two
methods. Without it, the server does not advertise change notifications, and
`subscriptions/listen` gives `-32601`.

```php
interface StreamingTransport extends Transport
{
    public function stream(Subscription $subscription): void; // send its messages; must not block
    public function cancel(int|string $requestId): void;      // the client ended it
}
```

Call `$subscription->next()` every `$subscription->pollIntervalMs` and send what it returns, until
`$subscription->hasEnded()`. Call `$subscription->cancel()` when the client is gone, and
`$subscription->end()` when your server stops. It returns the last message to send.

To send the [progress](tools.md#reporting-progress) that tools report, implement
`Contract\ProgressTransport`. Without it, the reports are dropped.

```php
interface ProgressTransport extends Transport
{
    public function acceptsProgress(): bool;          // can this client receive it?
    public function sendProgress(ToolRun $run): void; // send the reports, then the response
}
```

Send what `$run->next()` returns until `$run->hasEnded()`. Each call lets the tool go on until its
next report or its end, and the last message is the response. `validatePostExecution()` and
`write()` are not called for it. Call `$run->cancel()` when the client is gone.

A transport that has to compare a tool's arguments with something outside the message can
implement `Contract\ToolCallValidator`. `validateToolCall($arguments, $inputSchema)` is called
before the tool runs, and throws a `HeaderMismatchException` to reject the call.

Contract for the exceptions:

| Thrown from | Exception | Effect |
|-------------|-----------|--------|
| `validateInput()`, `read()`, `validatePreExecution()` | `ProcedureException` or `JsonRpc\Exception\ErrorException` | Turned into an error response, which is written to the transport |
| `read()` | `InputReadFailedException` | `-32700 Parse error` |
| `read()` | `InvalidRequestException` | `-32600 Invalid Request`, with the message's `id` |
| `read()` | `EndOfInputException` | Stops `serve()` cleanly |
| `write()` | `OutputWriteFailedException` | Propagates to the caller |

A WebSocket transport, for example, would use `read()` to wait for the next frame, throw
`EndOfInputException` when the socket closes, and use `serve()` to loop.
