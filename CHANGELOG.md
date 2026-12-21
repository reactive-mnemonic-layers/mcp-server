# Changelog

Notable changes to `alcedo-rml/mcp-server`. Versions follow
[Semantic Versioning](https://semver.org).

## Unreleased

### Added

- A tool can report progress while it runs: implement `Contract\RequireProgress`. The client gets
  `notifications/progress` if it sent a `progressToken`. Over HTTP, the response is an event stream
  then. Other tools are not affected. A custom transport can support it by implementing the new
  `Contract\ProgressTransport`. See [Reporting progress](docs/tools.md#reporting-progress)
  ([#70](https://github.com/reactive-mnemonic-layers/mcp-server/issues/70)).

### Documentation

- `handle()` calls on shared objects must not overlap in a server that handles several requests at
  once in one process, such as Swoole, Revolt or Amp: one client's call could get the request data
  of another. This also applies to 1.0.0. PHP-FPM and stdio are not affected. See
  [Several requests in one process](docs/transports.md#several-requests-in-one-process).

## 1.0.0 - 2026-12-20

The first stable release.

### Upgrade steps

- **Browsers can only use the server from `localhost`, unless you list their origins**
  ([#63](https://github.com/reactive-mnemonic-layers/mcp-server/issues/63)).
  If web pages call your server, also those on its own domain, pass
  `new OriginHeaderValidator(['https://app.example.com'])` in the `$validators` of
  `HttpTransport`. Otherwise they get `403`. The list replaces all default validators, so also
  pass `HttpMethodValidator`, `ContentTypeValidator` and `AcceptHeaderValidator`. Clients
  that send no `Origin` are not affected. See [Browser origins](docs/transports.md#browser-origins).
- **Input is only requested from clients that can give it**
  ([#49](https://github.com/reactive-mnemonic-layers/mcp-server/issues/49)):
  - If a tool or resources container asks for input the client did not declare support for, the
    client gets `-32021` instead of the request. To go on without the input in that case, check
    `Model\ClientCapabilities` first. See
    [What the client can do](docs/multi-round-trip.md#what-the-client-can-do).
  - An input request MCP does not define gives `-32603`.
  - `new InputRequestsResult([], '')` throws an `InvalidInputRequestsException`.
  - An `ErrorException` with `-32021` from your code is sent as `-32603` unless its data has the
    `requiredCapabilities` MCP requires.
- **Schemas of `SchemaAwareClass` tools are enforced completely**
  ([#48](https://github.com/reactive-mnemonic-layers/mcp-server/issues/48)):
  - Keywords that were ignored now count, such as `$ref`, `anyOf`, `const` and `uniqueItems`.
    Calls that passed before can fail. Check your tools, their output schemas too.
  - A schema that is invalid, or whose `$schema` is not 2020-12 or draft-07, makes every call to
    the tool fail with `-32603`. See [Supported JSON Schema](docs/tools.md#supported-json-schema).
  - Some valid texts of more than about 10,000 characters are rejected if the schema has a
    `pattern` that repeats a group, such as `^(?:[a-z]{4})*$`, or uses `.*?` or `.*`. Test your
    patterns with the longest text you allow, those of output schemas too
    ([#79](https://github.com/reactive-mnemonic-layers/mcp-server/pull/79)).
  - `opis/json-schema` is a new dependency.
- **Every `tools/call` over HTTP reads `ToolsContainer::list()`**: the library needs the listed
  input schema to check the `Mcp-Param-*` headers. If your list is slow to build, cache it. See
  [Repeating arguments in HTTP headers](docs/tools.md#repeating-arguments-in-http-headers). If it
  fails, so does the call
  ([#46](https://github.com/reactive-mnemonic-layers/mcp-server/issues/46)).
- **`Mcp-Name` must be encoded if it is not plain ASCII**, as `=?base64?…?=`. The raw UTF-8 text
  was accepted before. The `name` or `uri` in the body must be a string
  ([#46](https://github.com/reactive-mnemonic-layers/mcp-server/issues/46)).
- **`subscriptions/listen` opens a stream**, as the specification requires, instead of
  returning the pending notifications in its result
  ([#45](https://github.com/reactive-mnemonic-layers/mcp-server/issues/45)). If you configure a
  `SubscriptionsProcedure`:
  - Over HTTP, emit the response body piece by piece and flush after each one. `echo $body`
    never returns. See [Subscriptions](docs/subscriptions.md#over-http) and
    [`examples/http.php`](examples/http.php). Every open subscription occupies a PHP worker.
  - `NotificationEmitter::drain()` is replaced by `subscribe()`, which returns a
    `NotificationQueue` for one subscription. `emit()` is unchanged. Rewrite
    [your own emitter](docs/subscriptions.md#writing-your-own-emitter).
  - The server now advertises `listChanged` and `subscribe`. Pass the notifications your code
    really emits as the 2nd argument of `SubscriptionsProcedure`.
  - The `notifications` parameter of the request is required.
  - `SubscriptionsListenResult` has no `$pendingNotifications`, and the
    `com.alcedo-rml/pendingNotifications` entry in `_meta` is gone.

### Added

- Every pull request is tested on GitHub Actions: on PHP 8.4 and 8.5, with the lowest and the
  newest dependencies, and with the MCP conformance suite. See
  [Development](docs/development.md#continuous-integration)
  ([#68](https://github.com/reactive-mnemonic-layers/mcp-server/issues/68)).
- A prompt can ask the client for input: implement `Contract\ProvideInputRequests`. The input
  requests are checked against the client's capabilities, as for tools and resources. Other
  prompts are not affected
  ([#67](https://github.com/reactive-mnemonic-layers/mcp-server/issues/67)).
- A `LICENSE` file with the text of the MIT license that `composer.json` declares
  ([#66](https://github.com/reactive-mnemonic-layers/mcp-server/issues/66)).
- `Model\ClientCapabilities`: what the client declared in the `_meta` of a request
  ([#49](https://github.com/reactive-mnemonic-layers/mcp-server/issues/49)).
- JSON Schema 2020-12 and draft-07 for the input and output of tools, and
  `InvalidSchemaException` for schemas that cannot be used
  ([#48](https://github.com/reactive-mnemonic-layers/mcp-server/issues/48)).
- `x-mcp-header` in a tool's input schema: over HTTP, the `Mcp-Param-*` headers are checked
  against the arguments before the tool runs. A mismatch gives `400` and `-32020`
  ([#46](https://github.com/reactive-mnemonic-layers/mcp-server/issues/46)).
- Subscriptions are delivered live over stdio and Streamable HTTP. A custom transport can
  support them by implementing the new `Contract\StreamingTransport`; `Contract\Transport` is
  unchanged ([#45](https://github.com/reactive-mnemonic-layers/mcp-server/issues/45)).

### Fixed

- The examples run on PHP 8.4, and the HTTP example runs at all. Their logger used syntax of PHP
  8.5, and a constant that does not exist under a web server. The HTTP example no longer offers
  subscriptions, because one would block all other requests
  ([#65](https://github.com/reactive-mnemonic-layers/mcp-server/issues/65)).
- `composer.json` requires `alcedo-rml/json-rpc-server` `^2.4`. Versions before 2.4.0 were allowed,
  but the library does not work with them. `psr/container` and `psr/http-message`, which the
  library uses directly, are now listed too
  ([#64](https://github.com/reactive-mnemonic-layers/mcp-server/issues/64)).
- `tools/call` and `resources/read` check input requests against the client's capabilities,
  including the elicitation mode. A missing one gives `-32021` with `requiredCapabilities`, and
  status `400` over HTTP. Input requests given as a list, and the `properties` of a form without
  fields, are sent as JSON objects
  ([#49](https://github.com/reactive-mnemonic-layers/mcp-server/issues/49)).
- Schema validation accepts `1.0` as an `integer`, and counts characters instead of bytes for
  `minLength` and `maxLength`
  ([#48](https://github.com/reactive-mnemonic-layers/mcp-server/issues/48)).
- An `Mcp-Name` header encoded as `=?base64?…?=` is decoded before it is compared. Tools, prompts
  and resources whose name is not plain ASCII could not be used over HTTP
  ([#46](https://github.com/reactive-mnemonic-layers/mcp-server/issues/46)).

### Security

- The default check of the `Origin` header stops DNS rebinding. Before, a malicious website could
  call the tools of a server on the visitor's own machine
  ([#63](https://github.com/reactive-mnemonic-layers/mcp-server/issues/63)).
- An `Mcp-Name` or `Mcp-Param-*` header that the PSR-7 request has twice gives `-32020`. Joined to
  one value, they could match the body, although a gateway may have read only one of them. See
  [Repeated headers](docs/transports.md#repeated-headers)
  ([#79](https://github.com/reactive-mnemonic-layers/mcp-server/pull/79)).
- A value is rejected if PHP cannot finish matching it against a `pattern` or `patternProperties`
  of the schema, or if all matches together take too long. A long text could get past a pattern
  under `not`, and a list of texts could keep a process busy for minutes. During a validation,
  `pcre.backtrack_limit` is at most 10,000, which also rejects some long valid texts, for example
  if the pattern repeats a group. Still give texts with a `pattern` a `maxLength`, see
  [Supported JSON Schema](docs/tools.md#supported-json-schema)
  ([#79](https://github.com/reactive-mnemonic-layers/mcp-server/pull/79)).

## 0.9.0 - 2026-12-19

The first tagged version, a pre-release. The entries describe changes for projects that used the
`develop` branch before it.

### Upgrade steps

- **Error codes changed to those MCP `2026-07-28` allows**
  ([#43](https://github.com/reactive-mnemonic-layers/mcp-server/issues/43)):
  - A missing resource gives `-32602` instead of `-32002`. `McpErrorCodes::RESOURCE_NOT_FOUND`
    is removed. Throw the new `ResourceNotFoundException` from your resources container:

    ```php
    // before
    throw new ErrorException('Not found', McpErrorCodes::RESOURCE_NOT_FOUND->value, data: ['uri' => $uri]);
    // after
    throw new ResourceNotFoundException($uri);
    ```

  - `McpErrorCodes::RATE_LIMITED` is `-31029` instead of `-32029`. Replace the number in your
    code and in clients that check for it.
  - Other reserved codes that MCP does not define are sent as `-32603`. See
    [Reserved codes](docs/error-handling.md#reserved-codes).
- **`completion/complete` requires `argument.name` and `argument.value`**, both strings, as
  the specification does
  ([#43](https://github.com/reactive-mnemonic-layers/mcp-server/issues/43)).
- **`ReadResourceResult` has new constructor parameters before `$meta`.** `$ttlMs` and
  `$cacheScope` are now the 3rd and 4th parameters, in the same order as in the list
  results. Code that passes `$meta` as the 3rd argument gets a `TypeError`. This affects
  a resources container that returns its own `ReadResourceResult`. Pass `meta` and
  `additionalProperties` as named arguments
  ([#28](https://github.com/reactive-mnemonic-layers/mcp-server/pull/28)):

  ```php
  // before
  new ReadResourceResult('complete', $contents, $meta, $additionalProperties);
  // after
  new ReadResourceResult('complete', $contents, meta: $meta, additionalProperties: $additionalProperties);
  ```
- **Invalid caching hints throw a `ValidationException`.** `ttlMs` must be zero or
  positive, and `cacheScope` must be `"public"` or `"private"`. This applies to
  `Model\Server` and to every cacheable result. Such values were sent to the client before
  ([#32](https://github.com/reactive-mnemonic-layers/mcp-server/pull/32)).
- **`tools/list` accepts only cursors in the library's own format**, the base64 encoding
  of `<page size>|<page>`. A `ToolsContainer` no longer receives any other cursor
  ([#37](https://github.com/reactive-mnemonic-layers/mcp-server/pull/37)).
- **`ToolsContainer::list()` is called twice per `tools/list` request**, and an empty page
  ends the list. If you filter the tools, filter them before you slice the page
  ([#39](https://github.com/reactive-mnemonic-layers/mcp-server/pull/39)).
- **stdio servers should send PHP's own diagnostics to stderr**, with
  `ini_set('display_errors', 'stderr')` at the top of the script. See
  [Transports](docs/transports.md#stdio)
  ([#37](https://github.com/reactive-mnemonic-layers/mcp-server/pull/37)).

### Added

- `Exception\InvalidRequestException`, thrown by the transports for a message that is not a
  valid JSON-RPC request. `InputReadFailedException` is now only for unreadable input
  ([#41](https://github.com/reactive-mnemonic-layers/mcp-server/issues/41)).
- `Contract\ProvideCacheHints`: a resources container can set `ttlMs` and `cacheScope` of
  the `resources/read`, `resources/list` and `resources/templates/list` results
  ([#33](https://github.com/reactive-mnemonic-layers/mcp-server/pull/33)).
- `Utility\Cache::SCOPES`, the allowed cache scopes
  ([#32](https://github.com/reactive-mnemonic-layers/mcp-server/pull/32)).

### Fixed

- `server/discover` sends `"capabilities": {}` instead of `[]` for a server without tools,
  prompts, resources or completions. Clients that validate responses rejected it before
  ([#50](https://github.com/reactive-mnemonic-layers/mcp-server/issues/50)).
- Over HTTP, a request without `_meta`, or without the protocol version or client
  capabilities in it, and a body that is not valid JSON give status `400` instead of `200`.
  The error in the body is the same
  ([#47](https://github.com/reactive-mnemonic-layers/mcp-server/issues/47)).
- A missing, unknown or wrongly typed parameter gives `-32602` with a `reason`, instead of
  `-32099 "Procedure is not callable"` or `-32603`
  ([#43](https://github.com/reactive-mnemonic-layers/mcp-server/issues/43)).
- A malformed message no longer stops a stdio server, or escapes `McpServer::handle()` over
  HTTP, with an uncaught exception. A message that is JSON but not a valid request gives
  `-32600 Invalid Request`, with the request's `id` if it has one, instead of
  `-32700 Parse error`. Over HTTP the status is `400`
  ([#41](https://github.com/reactive-mnemonic-layers/mcp-server/issues/41)).
- Every method rejects a protocol version the server does not support with `-32022`, and
  over HTTP with status `400`. Only `server/discover` did; the others ran the request. A
  version that is not a string gives `-32602`
  ([#42](https://github.com/reactive-mnemonic-layers/mcp-server/issues/42)).
- A notification is never answered, even when it is invalid. `notifications/cancelled`
  without `_meta` got an error with `id: 0`. Over HTTP, an accepted notification gives
  `202` and a rejected one a `4xx` status, both without a body
  ([#44](https://github.com/reactive-mnemonic-layers/mcp-server/issues/44)).
- A response that cannot be encoded as JSON is replaced by `-32603 Internal error`, instead
  of stopping a stdio server
  ([#41](https://github.com/reactive-mnemonic-layers/mcp-server/issues/41)).
- `resources/read` results carry the required `ttlMs` and `cacheScope`. Clients that
  validate responses rejected them before
  ([#28](https://github.com/reactive-mnemonic-layers/mcp-server/pull/28)).
- `tools/list` leaves out `nextCursor` on the last page. Clients that follow it, such as
  MCP Inspector, never finished before
  ([#39](https://github.com/reactive-mnemonic-layers/mcp-server/pull/39)).
- A malformed `tools/list` cursor gives `-32602 Invalid params`, instead of PHP warnings
  and wrong next cursors
  ([#37](https://github.com/reactive-mnemonic-layers/mcp-server/pull/37)).

### Security

- The message and data of an `ErrorException` thrown by a container's `list()` or
  `listTemplates()` no longer reach the client, and the exception is logged. A
  `ValidationException` there gives `-32602` instead of `-32603`
  ([#35](https://github.com/reactive-mnemonic-layers/mcp-server/pull/35)).
