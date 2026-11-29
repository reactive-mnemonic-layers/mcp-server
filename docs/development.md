# Development

## Project layout

```text
.
├── composer.json
├── phpunit.xml.dist
├── examples/
│   ├── server.php        # a complete server: tools, prompts, resources, completions, subscriptions
│   ├── stdio.php         # stdio bootstrap: serve() until EOF
│   └── http.php          # HTTP bootstrap with nyholm/psr7
├── src/
│   ├── McpServer.php · McpProtocol.php · McpErrorCodes.php · Role.php
│   ├── Contract/         # interfaces
│   ├── Repository/       # interfaces implemented by applications
│   ├── Procedures/       # MCP method groups
│   ├── Transport/        # stdio, HTTP, Validation/
│   ├── Model/            # Server, Content/, Resource/, helper traits
│   ├── Result/           # results and definitions: Tool/, Prompt/, Resource/
│   ├── RateLimit/        # guard, config, attribute, enums
│   ├── Notification/     # in-memory emitter
│   ├── Validator/        # schema, name, icons
│   ├── Exception/
│   └── Utility/          # cache hints
├── tests/                # PHPUnit, same layout as src/
└── docs/                 # this documentation
```

## Setup and tests

```bash
composer install
vendor/bin/phpunit                                  # the whole suite
vendor/bin/phpunit tests/Procedures/ToolsTest.php   # one file
vendor/bin/phpunit --filter testRateLimit           # by test name
XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-text
```

The suite uses PHPUnit 13 and `nyholm/psr7` for the HTTP transport tests. It has no
external services. `src/Exception` is excluded from coverage.

## Trying the examples

```bash
cd examples
M='"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}'
printf '%s\n' \
  '{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{'"$M"'}}' \
  '{"jsonrpc":"2.0","id":2,"method":"prompts/get","params":{"name":"summarize","arguments":{"text":"Hello"},'"$M"'}}' \
  '{"jsonrpc":"2.0","id":3,"method":"resources/read","params":{"uri":"file:///example.txt",'"$M"'}}' \
| php stdio.php
```

## Conventions

- **PHP 8.4.** Typed constants, `readonly` classes, constructor promotion, enums,
  first-class callables and `array_any()` are all used.
- **Value objects validate in their constructors** and throw `ValidationException`. Keep
  new models `readonly` where possible.
- **Errors from called code are never passed to the client as they are.** In a
  procedure, create client-facing errors with `DeliberateErrorException::of()`, and run
  anything raised by called code through `SanitizesCalledCodeErrorsTrait`. Log through
  `logCalledCodeFailure()`, and use the `error_log()` fallback only for faults that no
  client can trigger.
- **Optional features cost nothing when they are off.** For example, nothing related to
  rate limiting runs, not even a `has()` call, when no guard is configured.
- **`_meta` keys under `com.alcedo-rml/` are reserved.** Strip them from anything a
  primitive contributes (`ReservedMetaTrait`).
- **PHPDoc everywhere.** Public members document their parameters, return values and
  exceptions. Comments explain *why*, especially for security-related branches.

## Adding a new MCP method group

1. Create `src/Procedures/FooProcedure.php` that implements `McpProcedure`, and also
   `McpPrimitive` if it advertises a capability, and `ServerAware` if it needs the
   `Server`.
2. Return `['foo/bar' => [static::class, 'bar']]` from `getProceduresMap()`. Method
   parameters are bound **by name** from `params`, so include `array $_meta`.
3. Add a nullable constructor parameter to `McpProtocol` (at the end, to stay backwards
   compatible) and call `loadProcedureMap()` for it in `init()`.
4. Add tests under `tests/Procedures/` and document the group in `docs/`.

## Known limitations

These are documented behaviours of the current code, listed here so that users are not
surprised by them:

| Area | Limitation |
|------|------------|
| Protocol negotiation | An unsupported `protocolVersion` in `server/discover` returns `-32603 Internal error` instead of the intended `-32022 UNSUPPORTED_PROTOCOL`. `UnsupportedProtocolVersionError` is a `ProcedureException`, which the JSON-RPC server treats as a generic exception when it is thrown inside a procedure. Other methods do not check the version at all. |
| Streaming | No SSE or other server push. `subscriptions/listen` answers right away with the notifications queued so far (polling), so `listChanged` is not advertised. |
| Batches | JSON-RPC batches are rejected by both transports. |
| Pagination | `tools/list` always returns a `nextCursor` (page + 1), even on the last page. `prompts/list`, `resources/list` and `resources/templates/list` pass the cursor on but never return a `nextCursor`. |
| Prompts | `prompts/get` cannot return `input_required`. A `PromptsContainer::get()` that returns `null` produces `-32603`; throw an `ErrorException` instead. |
| Notifications | `InMemoryNotificationEmitter` works for one process only, and `drain()` is shared by all clients. |
| Rate limiting | The default key resolver has no caller identity, so every caller of a tool shares one counter. |
| `examples/http.php` | Builds the PSR-7 request without copying the HTTP headers, so the transport rejects every request (`Content-Type` is "missing"). Copy the headers as shown in [Getting started](getting-started.md#step-6b-run-over-http). |
| Docblock | The docblock of `RateLimit\RateLimit` still mentions the removed `#[McpTool]` attribute. |
