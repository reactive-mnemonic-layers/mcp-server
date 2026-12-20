# Development

## Project layout

```text
.
├── composer.json
├── phpunit.xml.dist
├── CHANGELOG.md          # notable changes and upgrade steps
├── LICENSE               # MIT
├── examples/
│   ├── server.php        # a complete server configurations: tools, prompts, resources, completions, subscriptions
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
│   └── Conformance/      # test server and runner for the MCP conformance suite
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
external services. `src/Exception` is excluded from coverage. `ExamplesTest` runs the examples in
PHP processes of their own, the HTTP one on a free port of `127.0.0.1`.

The suite must also pass with the oldest dependencies that `composer.json` allows. Run this after
you change a constraint, or use something new from a dependency. Do it in a copy of the
repository, because it changes `composer.lock`:

```bash
composer update --prefer-lowest --prefer-stable
vendor/bin/phpunit
```

## Conformance suite

`tests/Conformance/run.sh` runs the server scenarios of
[`@modelcontextprotocol/conformance`](https://github.com/modelcontextprotocol/conformance) over HTTP
against `tests/Conformance/server.php`. It needs Node.js, and downloads the suite with `npx`:

```bash
tests/Conformance/run.sh                                  # all scenarios
tests/Conformance/run.sh --scenario tools-list --verbose  # one scenario
```

Scenarios that are known to fail are listed in `tests/Conformance/expected-failures.yml`. The run
fails if any other scenario fails, and also if a listed one passes: remove it from the list then.
Currently, none is listed.

## Continuous integration

`.github/workflows/ci.yml` runs for every pull request, and for pushes to `develop` and `main`:

- the tests on PHP 8.4 and 8.5, each with the lowest and the newest dependencies that
  `composer.json` allows
- `php -l` for all PHP files on PHP 8.4, `composer validate --strict` and `composer audit`
- the conformance suite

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
4. Add tests under `tests/Procedures/`, document the group in `docs/` and add it to `CHANGELOG.md`.

## Known limitations

These are documented behaviours of the current code, listed here so that users are not
surprised by them:

| Area | Limitation |
|------|------------|
| Streaming | A tool can send `notifications/progress` while it runs, but not `notifications/message`. Prompts and resources can send neither. Over stdio, a running call cannot be cancelled. |
| Concurrency | `handle()` calls on shared objects must not overlap, or one client's call can get the request data of another. See [Several requests in one process](transports.md#several-requests-in-one-process). |
| Batches | JSON-RPC batches are rejected by both transports. |
| Pagination | `tools/list` calls `ToolsContainer::list()` twice per request, because the second page tells it whether to return a `nextCursor`. `prompts/list`, `resources/list` and `resources/templates/list` pass the cursor on but never return a `nextCursor`. |
| Subscriptions | `InMemoryNotificationEmitter` works for one process only. Over HTTP, every open subscription occupies a PHP worker. On Windows, stdio notifications are only sent when the next message arrives. |
| Rate limiting | The default key resolver has no caller identity, so every caller of a tool shares one counter. |
