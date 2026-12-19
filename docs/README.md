# Documentation

This is the documentation for `alcedo-rml/mcp-server`, a PHP library for building
[Model Context Protocol](https://modelcontextprotocol.io) servers (protocol revision
`2026-07-28`).

New to the library? Read [Getting started](getting-started.md) first. It builds a working
server step by step. The other user guides cover one feature each, and the technical
documents explain how the library works inside.

## User guide

1. [Getting started](getting-started.md): install, wire up and run a server; connect a client.
2. [Tools](tools.md): expose functions the model can call.
3. [Prompts](prompts.md): expose reusable prompt templates.
4. [Resources](resources.md): expose readable data addressed by URI.
5. [Completions](completions.md): autocomplete prompt and resource-template arguments.
6. [Subscriptions & notifications](subscriptions.md): tell clients what changed.
7. [Multi-round-trip requests](multi-round-trip.md): ask the client for input in the middle of a request.
8. [Rate limiting](rate-limiting.md): throttle `tools/call`.
9. [Transports](transports.md): stdio, Streamable HTTP, and writing your own.
10. [Content & models](content-and-models.md): content blocks, annotations, icons, `_meta`, caching hints.
11. [Error handling & logging](error-handling.md): what clients see when something fails.

## Technical documentation

- [Architecture](architecture.md): components, class diagrams, the request lifecycle, design decisions.
- [`tools/call` internals](tools-call-internals.md): the full call pipeline and error classification.
- [API reference](api-reference.md): every public type, grouped by namespace.
- [Development](development.md): project layout, tests, conventions, known limitations.
- [Changelog](../CHANGELOG.md): notable changes and upgrade steps.

## Conventions used in these docs

- Namespaces are abbreviated: `McpServer\…` means `Alcedo\Rml\McpServer\…`, and
  `JsonRpc\…` means `Alcedo\Rml\JsonRpc\…`.
- The JSON examples are real responses from the library, reformatted for readability.
  Values such as timestamps differ between runs.
- `$META` in a request example stands for the `_meta` object that every request must carry:

  ```json
  "_meta": {
    "io.modelcontextprotocol/protocolVersion": "2026-07-28",
    "io.modelcontextprotocol/clientCapabilities": {}
  }
  ```
