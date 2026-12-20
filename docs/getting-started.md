# Getting started

This guide builds a complete MCP server: it explains each object you need, wires them
together, and runs the server over stdio and over HTTP.

- [Installation](#installation)
- [The building blocks](#the-building-blocks)
- [Step 1: describe the server](#step-1-describe-the-server)
- [Step 2: provide your data](#step-2-provide-your-data)
- [Step 3: create the procedure groups](#step-3-create-the-procedure-groups)
- [Step 4: the service container](#step-4-the-service-container)
- [Step 5: assemble the protocol and the server](#step-5-assemble-the-protocol-and-the-server)
- [Step 6a: run over stdio](#step-6a-run-over-stdio)
- [Step 6b: run over HTTP](#step-6b-run-over-http)
- [Talking to the server](#talking-to-the-server)
- [Connecting an MCP client](#connecting-an-mcp-client)
- [Next steps](#next-steps)

## Installation

```bash
composer require alcedo-rml/mcp-server
# only if you plan to serve over HTTP and have no PSR-7 implementation yet:
composer require nyholm/psr7
```

## The building blocks

```mermaid
flowchart LR
    subgraph app[Your application]
        SR[ServerRepository]
        TC[ToolsContainer]
        PC[PromptsContainer]
        RC[ResourcesContainer]
        CP[CompletionProvider]
        NE[NotificationEmitter]
    end

    subgraph lib[mcp-server]
        SP[ServerProcedure]
        TP[ToolsProcedure]
        PP[PromptsProcedure]
        RP[ResourcesProcedure]
        CPr[CompletionProcedure]
        SubP[SubscriptionsProcedure]
        MP[McpProtocol]
        MS[McpServer]
        T[Transport<br/>Stdio / Http]
    end

    TC --> TP
    PC --> PP
    RC --> RP
    CP --> CPr
    NE --> SubP
    SP & TP & PP & RP & CPr & SubP --> MP
    MP --> MS
    T --> MS
    SR -. "Server model" .-> MS
```

| Object | Role |
|--------|------|
| `Model\Server` | Describes your server: name, version, instructions, cache hints and an optional default rate limit. |
| *Containers / providers* | Interfaces **you** implement to supply tools, prompts, resources and completions. |
| *Procedure groups* (`Procedures\*`) | Implement the MCP methods on top of your containers. You only create the groups you need. |
| `McpProtocol` | The registry of every JSON-RPC method, built from the procedure groups. |
| `McpServer` | Reads a request from the transport, runs it and writes the response. |
| `Transport` | Moves JSON-RPC messages over stdio or HTTP. |

## Step 1: describe the server

```php
use Alcedo\Rml\McpServer\Model\Server;

$server = new Server(
    name: 'weather',
    serverVersion: '1.0.0',
    instructions: 'Use get_forecast to look up the weather for a city.',
    ttlMs: 3_600_000,        // how long clients may cache the discovery result
    cacheScope: 'public',
);
```

The library adds the protocol version it implements (`McpProtocol::MCP_VERSION`,
`2026-07-28`) to `supportedVersions`. It also fills `capabilities` with one entry for each
procedure group you configure. You can implement `Repository\ServerRepository`
(`findByName()` / `getDefault()`) if you serve several servers from one code base. The
library itself never calls it.

## Step 2: provide your data

Implement only the interfaces you need. The example below has a single tool. See
[Tools](tools.md), [Prompts](prompts.md), [Resources](resources.md) and
[Completions](completions.md) for the others.

```php
use Alcedo\Rml\McpServer\Exception\ToolExecutionException;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Psr\Container\NotFoundExceptionInterface;

final class ToolNotFound extends \RuntimeException implements NotFoundExceptionInterface {}

final class WeatherTools implements ToolsContainer
{
    private array $tools = [];
    
    public function __construct()
    {
        $this->tools = [
            'get_forecast' => function (string $city): array {
                if ($city === '') {
                    throw new ToolExecutionException('Please name a city');  // shown to the model
                }
    
                return ['city' => $city, 'forecast' => 'sunny', 'high' => 24];
            }
        ];
    }
    
    public function list(string $cursor): array
    {
        return [
            [
                'name'        => 'get_forecast',
                'title'       => 'Weather forecast',
                'description' => 'Returns the forecast for a city',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['city' => ['type' => 'string', 'description' => 'City name']],
                    'required'   => ['city'],
                ],
            ]
        ];
    }

    public function has(string $id): bool
    {
        return $id === 'get_forecast';
    }

    public function get(string $id): mixed
    {
        if (!$this->has($id)) {
            throw new ToolNotFound("Unknown tool $id");   // reported as METHOD_NOT_FOUND
        }

        return $this->tools['get_forecast'];
    }
}
```

## Step 3: create the procedure groups

```php
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;

$serverProcedure = new ServerProcedure();                  // server/discover
$toolsProcedure  = new ToolsProcedure(new WeatherTools()); // tools/list, tools/call
```

Every procedure group except `ServerProcedure` and `SubscriptionsProcedure` also accepts
an optional PSR-3 logger, and `ToolsProcedure` also accepts an optional `RateLimitGuard`.
In production, **pass a logger**. Without one, failures whose details are hidden from the
client are not recorded anywhere (see [Error handling](error-handling.md)).

```php
$toolsProcedure = new ToolsProcedure(new WeatherTools(), rateLimitGuard: null, logger: $logger);
```

## Step 4: the service container

`McpProtocol` registers each method as a pair such as `[ToolsProcedure::class, 'call']`.
The underlying JSON-RPC server resolves the class name through a **PSR-11 container**.
Use your framework's container, or a small map:

```php
use Psr\Container\ContainerInterface;

$services = new class ([
    ServerProcedure::class => $serverProcedure,
    ToolsProcedure::class  => $toolsProcedure,
]) implements ContainerInterface {
    public function __construct(private array $services) {}
    public function get(string $id): mixed { return $this->services[$id]; }
    public function has(string $id): bool { return isset($this->services[$id]); }
};
```

> The container must return **the same instances** you pass to `McpProtocol`. The protocol
> gives the `Server` model to those instances, and procedures such as `tools/call` read it.

## Step 5: assemble the protocol and the server

```php
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;

$protocol = new McpProtocol(
    serverProcedure: $serverProcedure,
    toolsProcedure: $toolsProcedure,
    promptsProcedure: null,          // not offered
    resourceProcedure: null,         // not offered
    provider: $services,
    subscriptionsProcedure: null,    // optional
    completionProcedure: null,       // optional
);

$mcp = new McpServer($protocol, new RequestFactory());
// $mcp->inDevMode();   // development only: puts exception details into error responses
```

A group you pass as `null` is not registered. Its methods answer `Method not found` and
it is left out of `capabilities`.

## Step 6a: run over stdio

stdio is the usual transport for servers that a desktop client starts as a subprocess.
`serve()` keeps reading newline-delimited JSON-RPC messages until the client closes stdin:

```php
use Alcedo\Rml\McpServer\Transport\StdioTransport;

ini_set('display_errors', 'stderr');   // at the top of the script, before anything can fail

$mcp->withTransport(new StdioTransport(STDIN, STDOUT))->serve($server);
```

> Write logs to **stderr** or to a file, never to stdout. stdout carries the protocol. The
> `ini_set()` call does the same for PHP's own warnings and errors.

## Step 6b: run over HTTP

The HTTP transport handles **one request per `handle()` call** and works with any PSR-7
implementation. With `nyholm/psr7` and plain PHP (PHP-FPM, `php -S`, Apache):

```php
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;

ini_set('display_errors', '0');                         // PHP warnings would make the JSON invalid

$psr17 = new Psr17Factory();
$request = $psr17->createServerRequest($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'])
    ->withBody($psr17->createStreamFromResource(fopen('php://input', 'r')));
foreach (getallheaders() as $name => $value) {          // the transport validates headers
    $request = $request->withHeader($name, $value);
}
$response = $psr17->createResponse()->withHeader('Content-Type', 'application/json');

$transport = new HttpTransport($request, $response, $logger);
$rpcResponse = $mcp->withTransport($transport)->handle($server);

// PSR-7 messages are immutable: take the response from the transport, because the
// transport may have replaced it (for example to set a 4xx status or 202).
$response = $transport->getOutput();
http_response_code($response->getStatusCode());
foreach ($response->getHeaders() as $name => $values) {
    foreach ($values as $i => $value) {
        header("$name: $value", $i === 0);
    }
}
if (!$rpcResponse->isNotification()) {
    $body = $response->getBody();
    if ($body->isSeekable()) {
        $body->rewind();
    }
    set_time_limit(0);                  // a subscription stays open: send each piece at once
    ini_set('zlib.output_compression', '0');    // it would hold the pieces back
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    while (!$body->eof()) {
        echo $body->read(8192);
        flush();
    }
}
```

[`examples/http.php`](../examples/http.php) is a complete version of this bootstrap. In a
framework (Symfony, Laravel, Slim and so on), take the PSR-7 request from the framework
and return `$transport->getOutput()` from your controller. If you offer
[subscriptions](subscriptions.md#over-http) or tools that
[report progress](tools.md#reporting-progress), return it as a streamed response.

> A process must finish `handle()` for one request before it starts the next. PHP-FPM always does.
> If your server handles several requests at once in one process, as with Swoole or Amp, read
> [Several requests in one process](transports.md#several-requests-in-one-process) first.

See [Transports](transports.md) for the headers the HTTP transport requires and the
HTTP status codes it returns.

## Talking to the server

Each request names its method and carries `_meta`:

```bash
M='"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}'
printf '%s\n' \
  '{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{'"$M"'}}' \
  '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"get_forecast","arguments":{"city":"Sofia"},'"$M"'}}' \
| php stdio.php
```

`server/discover` returns what the server supports:

```json
{
  "jsonrpc": "2.0", "id": 1,
  "result": {
    "resultType": "complete",
    "_meta": { "io.modelcontextprotocol/serverInfo": { "name": "weather", "version": "1.0.0" } },
    "supportedVersions": ["2026-07-28"],
    "capabilities": { "tools": {} },
    "instructions": "Use get_forecast to look up the weather for a city.",
    "ttlMs": 3600000,
    "cacheScope": "public"
  }
}
```

The tool call returns its array as both text and structured content:

```json
{
  "jsonrpc": "2.0", "id": 2,
  "result": {
    "resultType": "complete",
    "_meta": { "io.modelcontextprotocol/serverInfo": { "name": "weather", "version": "1.0.0" } },
    "content": [{ "type": "text", "text": "{\"city\":\"Sofia\",\"forecast\":\"sunny\",\"high\":24}" }],
    "isError": false,
    "structuredContent": { "city": "Sofia", "forecast": "sunny", "high": 24 }
  }
}
```

Over HTTP the same call looks like this:

```bash
curl -s http://localhost:8080/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json' \
  -H 'MCP-Protocol-Version: 2026-07-28' \
  -H 'Mcp-Method: tools/call' \
  -H 'Mcp-Name: get_forecast' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"get_forecast","arguments":{"city":"Sofia"},"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'
```

## Connecting an MCP client

Most desktop clients start stdio servers from a JSON configuration. The exact file
depends on the client, but the entry usually looks like this:

```json
{
  "mcpServers": {
    "weather": {
      "command": "php",
      "args": ["/absolute/path/to/stdio.php"]
    }
  }
}
```

The client must speak protocol revision `2026-07-28`, which sends `_meta` on every
request and has no `initialize` handshake. If a request asks for a
version the server does not support, the client gets `-32022` and the list of supported versions:

```json
{"code":-32022,"message":"Unsupported protocol version","data":{"supported":["2026-07-28"],"requested":"1999-01-01"}}
```

## Next steps

- Add [prompts](prompts.md), [resources](resources.md) and [completions](completions.md).
- Validate tool input and output with [schemas](tools.md#input-and-output-schemas).
- Protect expensive tools with [rate limiting](rate-limiting.md).
- Read the [architecture](architecture.md) to see how a request flows through the library.
- Look at [`examples/server.php`](../examples/server.php), which uses every feature together.
