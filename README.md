# MCP Server for PHP

`alcedo-rml/mcp-server` is a PHP 8.4 library for building
[Model Context Protocol](https://modelcontextprotocol.io) (MCP) servers. It implements
the **`2026-07-28`** revision of the protocol on top of
[`alcedo-rml/json-rpc-server`](https://github.com/reactive-mnemonic-layers/json-rpc-server) and lets you expose
**tools**, **prompts**, **resources**, **completions** and **change notifications** to MCP
clients (LLM hosts, IDEs, agents) over **stdio** or **Streamable HTTP**.

The library is framework-agnostic: you provide the data through small repository
interfaces and a PSR-11 container, and the library takes care of the protocol. It validates
requests, negotiates the protocol version, validates arguments against JSON Schema,
builds results, sanitizes errors and limits request rates.

## Features

- **MCP methods**: `server/discover`, `tools/list`, `tools/call`, `prompts/list`,
  `prompts/get`, `resources/list`, `resources/read`, `resources/templates/list`,
  `completion/complete`, `subscriptions/listen`.
- **Transports**: newline-delimited JSON over **stdio** (long-running loop), and
  **Streamable HTTP** on any PSR-7 implementation. The HTTP transport checks the
  `Origin`, method, `Content-Type`, `Accept` and `MCP-Protocol-Version` / `Mcp-Method` /
  `Mcp-Name` headers.
- **Subscriptions**: clients receive change notifications over an open stream, on both
  transports.
- **Progress**: a tool can report how far it is while it runs, on both transports.
- **Tools**: closures, invokable objects, `[object, 'method']` and static-method callables, or
  static content. Optional input/output **JSON Schema validation**, structured content,
  annotations, icons and `_meta`.
- **Multi-round-trip requests**: a tool, prompt or resource can pause, ask the client for
  input (for example an elicitation form) and continue when the client answers.
- **Rate limiting** for `tools/call`: per-tool attribute, dynamic per-call config,
  self-managed limits, or a server-wide default. You choose the store and how keys are built.
- **Safe error handling**: internal exception details never reach the client. They go
  to your PSR-3 logger instead.
- **Typed models** for content blocks (text, image, audio, embedded resource, resource
  link), annotations, icons, prompts, resources and results. Each model validates itself.

## Requirements

- PHP **>= 8.4**
- `alcedo-rml/json-rpc-server` ^2.4
- `opis/json-schema` ^2.6 (validates tool input and output)
- `psr/log` ^3, `psr/container` ^2, `psr/http-message` ^2
- A PSR-7 implementation (for example `nyholm/psr7`) if you use the HTTP transport

## Installation

```bash
composer require alcedo-rml/mcp-server
```

## Quick start

A minimal stdio server with a single `add` tool:

```php
<?php
ini_set('display_errors', 'stderr');   // stdout carries the protocol

require __DIR__ . '/vendor/autoload.php';

use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use Psr\Container\ContainerInterface;

// 1. Describe and resolve your tools.
final class Tools implements ToolsContainer
{
    private array $tools = [];
    
    public function __construct()
    {
        $this->tools = [
            'add' => fn (int $a, int $b): int => $a + $b,   // a Closure is run with the arguments
        ];
    }
    
    public function list(string $cursor): array
    {
        return [
            [
                'name' => 'add',
                'description' => 'Adds two integers',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']],
                    'required' => ['a', 'b'],
                ],
            ]
        ];
    }

    public function has(string $id): bool
    {
        return $id === 'add';
    }

    public function get(string $id): mixed
    {
        return $this->has($id) ? $this->tools[$id] : null;
    }
}

// 2. Create the procedure groups and a PSR-11 container that resolves them by class name.
$serverProcedure = new ServerProcedure();
$toolsProcedure  = new ToolsProcedure(new Tools());

$services = new class ([
    ServerProcedure::class => $serverProcedure,
    ToolsProcedure::class  => $toolsProcedure,
]) implements ContainerInterface {
    public function __construct(private array $services) {}
    public function get(string $id): mixed { return $this->services[$id]; }
    public function has(string $id): bool { return isset($this->services[$id]); }
};

// 3. Assemble the protocol and the server, then serve stdin/stdout until EOF.
$protocol = new McpProtocol($serverProcedure, $toolsProcedure, null, null, $services);

(new McpServer($protocol, new RequestFactory()))
    ->withTransport(new StdioTransport(STDIN, STDOUT))
    ->serve(new Server('calculator', '1.0.0', 'A tiny calculator'));
```

Try it from a shell:

```bash
echo '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"add","arguments":{"a":2,"b":3},"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}' | php server.php
# {"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","_meta":{...},"content":[{"type":"text","text":"5"}],"isError":false}}
```

Every request must carry `_meta` with `io.modelcontextprotocol/protocolVersion` and
`io.modelcontextprotocol/clientCapabilities`. This is how the `2026-07-28` revision works:
there is no `initialize` handshake, and each request is self-describing.

The [`examples/`](examples) folder contains a complete server with tools, prompts,
resources, completions and (over stdio) subscriptions, and bootstraps for stdio and HTTP.

## Documentation

The full documentation is in [`docs/`](docs/README.md).

**User guide**

| Guide | What it covers |
|-------|----------------|
| [Getting started](docs/getting-started.md) | Installation, wiring a server, running it over stdio and HTTP, connecting a client |
| [Tools](docs/tools.md) | Tool descriptors, the callable shapes that run, schemas, return values, errors, `_meta`, progress |
| [Prompts](docs/prompts.md) | Prompt definitions, arguments, message templates, content types, custom prompts |
| [Resources](docs/resources.md) | Resources, templates, reading contents, not-found handling, caching hints |
| [Completions](docs/completions.md) | Argument autocompletion for prompts and resource templates |
| [Subscriptions & notifications](docs/subscriptions.md) | `subscriptions/listen`, emitting notifications, streaming over stdio and HTTP |
| [Multi-round-trip requests](docs/multi-round-trip.md) | Pausing a request to ask the client for input (elicitation) |
| [Rate limiting](docs/rate-limiting.md) | Attribute, dynamic and self-managed limits, stores, key resolvers |
| [Transports](docs/transports.md) | stdio and Streamable HTTP, header validation, HTTP status codes, custom transports |
| [Content & models](docs/content-and-models.md) | Content blocks, annotations, icons, `_meta`, the reserved namespace, caching hints |
| [Error handling & logging](docs/error-handling.md) | Error codes, what clients see, logging, dev mode |

**Technical documentation**

| Document | What it covers |
|----------|----------------|
| [Architecture](docs/architecture.md) | Components, class diagrams, request lifecycle, design decisions |
| [`tools/call` internals](docs/tools-call-internals.md) | Step-by-step flow and the error classification of a tool call |
| [API reference](docs/api-reference.md) | Every public class and interface, grouped by namespace |
| [Development](docs/development.md) | Project layout, running tests, conventions, known limitations |
| [Changelog](CHANGELOG.md) | Notable changes and upgrade steps |

## Development

```bash
composer install
vendor/bin/phpunit
```

See [Development](docs/development.md) for the project layout and conventions.

## License

[MIT](LICENSE)
