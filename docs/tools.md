# Tools

Tools are functions that the model can call. The library exposes them through two methods:

| Method | Purpose |
|--------|---------|
| `tools/list` | Lists the tools the server offers (name, description, schemas and so on). |
| `tools/call` | Runs a tool with arguments and returns its result. |

You provide tools by implementing `Repository\ToolsContainer` and passing it to
`Procedures\ToolsProcedure`.

- [The `ToolsContainer` interface](#the-toolscontainer-interface)
- [Tool descriptors (`tools/list`)](#tool-descriptors-toolslist)
- [What `get()` may return](#what-get-may-return)
- [Return values and how they become results](#return-values-and-how-they-become-results)
- [Input and output schemas](#input-and-output-schemas)
- [Reporting errors from a tool](#reporting-errors-from-a-tool)
- [Contributing `_meta` to the result](#contributing-_meta-to-the-result)
- [Reading the request's `_meta`](#reading-the-requests-_meta)
- [Reporting progress](#reporting-progress)
- [Pagination](#pagination)
- [A complete class-based tool](#a-complete-class-based-tool)

## The `ToolsContainer` interface

```php
namespace Alcedo\Rml\McpServer\Repository;

interface ToolsContainer extends \Psr\Container\ContainerInterface
{
    /** @return array Tool descriptors for the requested page; empty past the end */
    public function list(string $cursor): array;

    // inherited from PSR-11:
    // public function get(string $id): mixed;   // resolves the tool to run
    // public function has(string $id): bool;    // is this tool registered?
}
```

- `get()` resolves a tool by name for `tools/call`. For an unknown name, throw a PSR-11
  `NotFoundExceptionInterface`. The client then gets `-32601 Method not found`.
- `has()` must answer truthfully. Rate limiting and error classification rely on it to
  tell made-up names from real tools whose construction failed.

Because the interface extends PSR-11, the container of a framework such as Symfony DI or
PHP-DI can be the tools container itself. You only add `list()`.

## Tool descriptors (`tools/list`)

`list()` returns an array of **descriptor arrays**, which are serialized to the client as
they are. Use the field names of the MCP specification:

```php
[
    'name'         => 'get_forecast',              // required, unique
    'title'        => 'Weather forecast',          // optional, for display
    'description'  => 'Returns the forecast for a city',
    'inputSchema'  => [                            // JSON Schema of the arguments
        'type' => 'object',
        'properties' => ['city' => ['type' => 'string']],
        'required' => ['city'],
    ],
    'outputSchema' => [ /* JSON Schema of structuredContent */ ],
    'annotations'  => new ToolAnnotations(title: 'Weather', readOnlyHint: true, openWorldHint: true),
    'icons'        => [new Icon('https://example.com/sun.png', 'image/png', ['48x48'])],
    '_meta'        => ['com.example/owner' => 'weather-team'],
]
```

This format matches the arrays that many frameworks already produce (for example
Symfony's MCP bundle), so you can return those arrays directly.

`Result\Tool\ToolAnnotations` takes optional `title`, `readOnlyHint`, `destructiveHint`,
`idempotentHint` and `openWorldHint`, and serializes only the fields that are set.

> **The descriptor is only what the client sees.** Schema validation in `tools/call` is
> controlled by the tool **object**, through [`SchemaAwareClass`](#input-and-output-schemas),
> not by `inputSchema` in the descriptor. Return the same schema from both places to
> keep them in sync.

## What `get()` may return

`ToolsProcedure` decides from the type of the value whether to **run** it or to return it
**as content**:

| `get()` returns | Behaviour |
|-----------------|-----------|
| `Closure`, including first-class callables such as `search(...)` and `Tool::run(...)` | **Run** with the arguments |
| An object with `__invoke()` | **Run** |
| `[$object, 'method']`, where the method is public | **Run** |
| `[ClassName::class, 'method']`, where the method is public and static | **Run** |
| Any string, even `'strlen'` or `'Foo::bar'` | Returned as **content** |
| A pair that only works through `__call` / `__callStatic`, or `'parent::x'` | Returned as **content** |
| Any other array or object | Returned as **content** |

Arguments are passed **by name** (`$tool(...$arguments)`), so the keys of the JSON
arguments must match the parameter names:

```php
// {"name":"add","arguments":{"a":2,"b":3}}  →  $tool(a: 2, b: 3)
public function get(string $id): mixed
{
    return match ($id) {
        'add'    => fn (int $a, int $b): int => $a + $b,
        'search' => [$this->searchService, 'search'],
        'now'    => Clock::now(...),
        default  => throw new ToolNotFound($id),
    };
}
```

When the arguments do not fit the parameters (an unknown name, a missing required
parameter or a wrong type), the client gets `-32602 Invalid params` with the message
*"The arguments do not match the tool's parameters"*. PHP's own message, which names
internal classes and files, is not sent.

> To return a **string** as content, return it directly. To **run** a function or a
> static method, return a first-class callable (`strlen(...)`) or an array pair, never a
> string.

## Return values and how they become results

The value a tool returns (or the content value from `get()`) becomes a `tools/call` result:

| Return value | Result |
|--------------|--------|
| A `Result` subclass, for example `InputRequestsResult` or your own `Result\Tool\Tool` | Sent **as is**. Nothing is added, not even the server or rate-limit `_meta`. A request for input is sent only if [the client can give it](multi-round-trip.md#what-the-client-can-do). |
| A `ContentBlock` (`TextContent`, `ImageContent` and so on) | `content: [block]` |
| An array, or an object that is not a `ContentBlock` | `content: [text(JSON)]` **and** `structuredContent: value` |
| A scalar (string, int, float or bool) | `content: [text(value)]` |

```php
return 'It is sunny';                              // text content
return ['city' => 'Sofia', 'high' => 24];          // text (JSON) + structuredContent
return new ImageContent(base64_encode($png), 'image/png');
return new Tool('complete', [$text, $image], structuredContent: $data);   // full control
```

Every successful result carries the server's `_meta`
(`io.modelcontextprotocol/serverInfo`), any `_meta` the tool contributes, and, when rate
limiting is enabled, `com.alcedo-rml/rateLimit`.

## Input and output schemas

When the resolved tool **object** implements `Contract\SchemaAwareClass`, the library checks
the arguments against `getInputSchema()` **before** the call and the structured result
against `getOutputSchema()` **after** it:

```php
use Alcedo\Rml\McpServer\Contract\SchemaAwareClass;

final class AddTool implements SchemaAwareClass
{
    public function __invoke(int $a, int $b): array
    {
        return ['sum' => $a + $b];
    }

    public static function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']],
            'required' => ['a', 'b'],
        ];
    }

    public static function getOutputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['sum' => ['type' => 'integer']],
            'required' => ['sum'],
        ];
    }
}
```

Arguments that do not match the schema return `-32602 Invalid params`, and the error tells
the client what was wrong:

```json
{"code":-32602,"message":"Invalid params","data":{
  "tool":"add","arguments":"{\"a\":\"x\",\"b\":3}",
  "validation_message":"Value at \"a\" must be of type \"integer\""}}
```

A result that does not match the output schema is a server-side fault. The client gets
`-32603 Internal error`, and the details go to the logger.

The output schema is checked against the **structured** value when the tool returns an
array. For any other return value it is checked against the content block's parameters
(for text: `{"text": "..."}`). If a tool returns plain text, make `getOutputSchema()`
return `[]`, which turns the check off.

### Supported JSON Schema

Schemas are validated with [`opis/json-schema`](https://opis.io/json-schema) in these dialects:

| `$schema` | Dialect |
|-----------|---------|
| none, or `https://json-schema.org/draft/2020-12/schema` | 2020-12 |
| `http://json-schema.org/draft-07/schema#` | draft-07 |

Any other `$schema`, or a schema that is not valid, is a mistake on the server. Every call to the
tool then gives `-32603` with the reason in `validation_message`, and the reason is logged. The tool
does not run, also when only its output schema is at fault. An empty
schema (`[]`) accepts anything.

What to know when you write a schema:

- **`$ref` only works inside the schema**, such as `#/$defs/address`. Other addresses are never
  fetched and give an error.
- **`$dynamicRef`** and `$recursiveRef` are not supported and give an error.
- **`format`** and `contentEncoding`, `contentMediaType` and `contentSchema` only describe the value.
  They are not checked. Use `pattern`, or check the value in the tool.
- **`pattern`** is a PHP (PCRE) expression. Write `\p{L}`, not `\p{Letter}`. If PHP gives up on a
  long text, because the pattern needs too much backtracking, the value is rejected. Avoid patterns
  such as `(a|b)*`, write `[ab]*`.

  **Always give a `maxLength` to a text with a `pattern` that comes from an untrusted client**, and
  a `propertyNames` with one to an object with `patternProperties`. They are checked first, but only
  if they are in the same schema object, not behind a `$ref` or in another part of an `allOf`.

  All matches together may take about 3 seconds, which is checked after each match. For a single
  one, the library lowers PHP's `pcre.backtrack_limit` to 10,000 during the validation, unless yours
  is lower. This stops most slow matches, but not every one: with `[a-z]{3,}\d`, a text of 1 MB made for it can still
  block the process for half a minute. Keep `pcre.jit` on, which is the default, because many
  patterns are slower without it.

  The lower limit also rejects **some long valid texts**, typically from about 10,000 characters or
  repetitions, with patterns such as:

  - A repeated group: `^(?:[A-Za-z0-9+/]{4})*$` fails from about 40,000 characters. Repeat a single
    character class instead, such as `^[A-Za-z0-9+/]*$`.
  - A lazy quantifier: `^.*?foo$`. Use `foo$`.
  - A `.*` in the middle or in a lookahead: `foo.*bar` or `^(?!.*foo)`.

  Where exactly depends on the text, the version of PCRE and `pcre.jit`, so test your patterns with
  the longest text you allow. **This applies to the output schema too**: the tool has already run
  when its result is rejected. If a result can be that long, leave the `pattern` out there.

  The library cannot lower the limit if `ini_set()` is disabled, or if PHP-FPM sets the value with
  `php_admin_value`. Set `pcre.backtrack_limit` to 10,000 in the configuration of PHP then.
- **`{}` and `[]` are the same empty array in PHP**, and `{"0": "a"}` is the same as `["a"]`. The
  schema decides which one it is, so always give a `type`. If both are allowed, or neither is named,
  the value is accepted if one of them matches. The tool gets the same PHP array in every case.
- **The work is limited**: a schema can nest 128 levels deep, and one validation can go through 256
  nested and 300,000 subschemas in total. Large values count for more. A list of
  100,000 numbers takes about a third of it. Beyond that, the value is rejected, as it is if its
  patterns take too long.

### Repeating arguments in HTTP headers

Load balancers and gateways can route a call by an argument without reading the body, if the
client repeats the argument in a header. Mark it with `x-mcp-header` in the input schema:

```php
'inputSchema' => [
    'type' => 'object',
    'properties' => [
        'region' => ['type' => 'string', 'x-mcp-header' => 'Region'],
        'query'  => ['type' => 'string'],
    ],
    'required' => ['region', 'query'],
],
```

Over HTTP, the client then sends `Mcp-Param-Region: us-west1` with
`"arguments": {"region": "us-west1", …}`. The library checks every such header **before** the
tool runs, so a gateway and the tool always act on the same value. A header that is missing,
malformed or different gives `400` and `-32020`, as does one for an argument that is absent or
`null`. Integers are compared as numbers, so `42.0` equals `42`. stdio has no headers, and the
annotation has no effect there. See also [repeated headers](transports.md#repeated-headers).

The annotation has these rules. **Clients hide the whole tool from the model if one is broken**,
and the library does not check them for you:

- The value is a valid header name part: letters, digits and ``!#$%&'*+-.^_`|~``, not empty.
- It is unique in the schema, ignoring case.
- The argument is a `string`, `integer` or `boolean`, not a `number`.
- It is under `properties`, also of nested objects, but not inside `items`, `anyOf`, `$ref` and
  the like.

> Do not mark passwords, tokens or personal data. Every proxy on the way can read and log
> headers.

The library takes the annotations from the tool's descriptor in `ToolsContainer::list()`, which
is what clients see, and uses `getInputSchema()` only for a tool that is not listed. So the list
is searched, page by page until the tool is found, on **every `tools/call` over HTTP**. If yours is
slow to build, cache it. If it fails, so does the call, with `-32603`.

## Reporting errors from a tool

| What is thrown, and where | The client receives |
|---------------------------|---------------------|
| `Exception\ToolExecutionException`, from anywhere in the tool | A **result** with `isError: true` and **your message**. Use this for errors the model should see and react to. |
| Any other `Exception` from the tool **body**, including `ValidationException` and JSON-RPC `ErrorException` | A **result** with `isError: true` and the generic text *"The tool failed to complete the request."* The real exception is logged at `warning`. |
| A PHP `Error` from the tool body (for example `DivisionByZeroError`) | A protocol error, `-32603 Internal error`. Logged at `error`. |
| A `ValidationException` from a hook (`getMeta()`, `setRequestState()` and so on) or from the tool's construction in `get()` | `-32602 Invalid params`, without the message. |
| A JSON-RPC `ErrorException` from a hook or from `get()` | Its **code** is kept. The message and data are replaced by safe values. |

```php
use Alcedo\Rml\McpServer\Exception\ToolExecutionException;

if (!$this->weather->knows($city)) {
    throw new ToolExecutionException("No forecast available for $city");
}
```

```json
{"resultType":"complete","content":[{"type":"text","text":"No forecast available for Atlantis"}],"isError":true}
```

See [Error handling](error-handling.md) for the full rules and
[`tools/call` internals](tools-call-internals.md) for every branch.

## Contributing `_meta` to the result

A tool object that implements `Contract\ProvideMeta` can add entries to the result's
`_meta` after it runs:

```php
use Alcedo\Rml\McpServer\Contract\ProvideMeta;

final class SearchTool implements ProvideMeta
{
    private array $meta = [];

    public function __invoke(string $query): array
    {
        $hits = $this->index->search($query);
        $this->meta = ['com.example/searchTimeMs' => $hits->timeMs];

        return $hits->toArray();
    }

    public function getMeta(): array
    {
        return $this->meta;
    }
}
```

The server's own keys win when a key is used twice. Every key under the reserved
`com.alcedo-rml/` prefix is **removed** (the match ignores case), so a tool cannot forge,
for example, the rate-limit data. See
[Content & models](content-and-models.md#_meta-and-the-reserved-namespace).

## Reading the request's `_meta`

A tool object that implements `Contract\RequireMeta` receives the request's `_meta` before
it runs (and before its rate-limit hooks run). `Model\RequestMetaAwareTrait` implements it:

```php
use Alcedo\Rml\McpServer\Contract\RequireMeta;
use Alcedo\Rml\McpServer\Model\RequestMetaAwareTrait;

final class WhoAmI implements RequireMeta
{
    use RequestMetaAwareTrait;

    public function __invoke(): string
    {
        $client = $this->getRequestMeta()['io.modelcontextprotocol/clientInfo']['name'] ?? 'unknown';

        return "You are using $client";
    }
}
```

> If the container returns **the same instance** for every call (a shared service), the
> injected state stays on the object until the next call overwrites it. Read it only while
> `__invoke()` runs. In a server that handles several requests at once in one process, see
> [Several requests in one process](transports.md#several-requests-in-one-process).

## Reporting progress

A tool object that implements `Contract\RequireProgress` can tell the client how far it is
while it runs. `Model\ProgressAwareTrait` implements it:

```php
use Alcedo\Rml\McpServer\Contract\RequireProgress;
use Alcedo\Rml\McpServer\Model\ProgressAwareTrait;

final class ImportTool implements RequireProgress
{
    use ProgressAwareTrait;

    public function __invoke(array $files): string
    {
        foreach ($files as $i => $file) {
            $this->reportProgress($i, count($files), "Importing $file");
            $this->importer->import($file);
        }

        return 'Imported ' . count($files) . ' files';
    }
}
```

The total and the message are optional. A report is only sent if the client asked for it with a
`progressToken` in the request's `_meta`, so the tool can always report. What to know:

- **`progress` must increase.** A report that is not higher than the last one is dropped, as are
  reports after the tool has ended.
- **Every other report is sent.** Do not report thousands of small steps one by one.
- **Over HTTP, the response becomes an event stream** with the first report. The tool then runs
  while your code reads the response body, so emit the body
  [piece by piece](subscriptions.md#over-http). If nobody reads it, the tool does not finish. A
  client whose `Accept` header does not allow `text/event-stream`, or gives it `q=0`, gets the
  result alone.
- **The HTTP status is 200 once a report was sent.** An error after that is the last message of
  the stream. A call that ends without a report is answered as usual.
- **If the client closes the HTTP stream, the tool stops** at one of its next reports, as MCP
  requires. `finally` blocks run, `catch` blocks do not. Release locks and roll back transactions
  in `finally`. Over stdio, a running call cannot be cancelled. Code that emits the body itself and
  gives up early should call `$body->close()`. Otherwise the tool only stops once nothing holds the
  response and the transport any more.
- **Other calls may run while the tool is paused**, if your server keeps several response bodies
  open in one process. They use the same process-wide state and the same shared connections. So do
  not report while you have changed such state, for example with `set_error_handler()` or
  `chdir()`, and do not report inside a transaction on a shared connection: the other calls would
  write into that transaction, and lose their data if it is rolled back. Report before and after
  it, or give the tool a connection of its own. With PHP-FPM and stdio, this cannot happen.
- **The tool has a smaller stack when the client asks for progress.** A fiber's C stack is set by
  `fiber.stack_size` and is much smaller than that of the main program. Code that PHP runs natively
  and recursively, such as `json_decode()` or `serialize()` on deeply nested data, gets about a
  quarter of the depth there. The check of a structured result against the output schema runs in
  the fiber too. If such data can be deeply nested, raise `fiber.stack_size` in `php.ini`. Too deep
  data fails with an error (`-32603`), it does not crash PHP.
- **The tool is paused during a report.** It runs in a PHP `Fiber`, so it must not suspend that
  fiber itself. Code that waits through an event loop, such as Revolt or Amp, does, and gets a
  `LogicException`. If it catches that and suspends again, the tool is stopped: the call fails,
  and its `finally` blocks run. Do not report while an output buffer of the tool (`ob_start()`) is
  open: over HTTP, it would swallow the event.

Every call runs on its own **copy** of the tool object (`clone`), because another call can start
while one is paused. What the tool changes in its own properties while it runs, such as a counter
for its [own rate limit](rate-limiting.md#3-the-tool-decides-itself-selfratelimited), is therefore
gone afterwards. Objects it refers to are shared as usual. So the tool must be safe to clone:

- **References to itself** still point to the original, for example a closure such as
  `$this->import(...)` that the constructor stored in a property, or a helper that was given
  `$this`. Progress reported through them is lost, and they may read the `_meta` or the request
  state of another client's call. Create them when they are needed, or again in `__clone()`:

  ```php
  public function __construct()
  {
      $this->handlers = ['import' => $this->import(...)];
  }

  public function __clone()
  {
      $this->handlers = ['import' => $this->import(...)];
  }
  ```
- **A destructor** runs after every call, for the copy. If it closes a file or a connection that
  the constructor opened, the next call finds it closed. Keep such a resource in an object of its
  own, which closes it: the copies share that object.

A tool that cannot be cloned, because its `__clone()` is private or throws, runs without progress.

## Pagination

`tools/list` passes a cursor to `list()`. When the client sends no cursor, the library
uses `base64_encode('10|1')` (page size 10, page 1). While there are more tools, the
response carries a `nextCursor` with the page number increased by one. If you have only a
few tools, ignore the cursor and always return all of them. Otherwise decode it to page
your data:

```php
public function list(string $cursor): array
{
    [$size, $page] = array_map('intval', explode('|', base64_decode($cursor)));

    return array_slice($this->descriptors, ($page - 1) * $size, $size);
}
```

The library validates the cursor before it calls `list()`: it must decode to
`<page size>|<page>`, two non-negative integers whose product fits in a PHP integer. Any
other cursor gives `-32602 Invalid params` with the data `{"cursor": "…"}`. The client can
still change both numbers, so limit the page size if a large page is expensive for you.

When `list()` throws, the client gets the same `{"cursor": …}` data, never your message. An
`ErrorException` keeps only its code, and a `ValidationException` gives `-32602`. See
[Error handling](error-handling.md).

> To learn whether there is a next page, the library calls `list()` a second time, with the
> next cursor. `nextCursor` is left out when that page is empty or the same as the current
> one, so return an empty array past the end. If the second call throws, the current page is
> still returned, with a `nextCursor`.
>
> An empty page always ends the list. If you filter the tools, for example by permission,
> filter them **before** you slice the page. Otherwise a page whose tools are all filtered
> out hides every tool after it.

## A complete class-based tool

```php
use Alcedo\Rml\McpServer\Contract\ProvideMeta;
use Alcedo\Rml\McpServer\Contract\SchemaAwareClass;
use Alcedo\Rml\McpServer\Exception\ToolExecutionException;
use Alcedo\Rml\McpServer\RateLimit\RateLimit;
use Alcedo\Rml\McpServer\Result\Tool\ToolAnnotations;

#[RateLimit(30, 'minute')]
final class ForecastTool implements SchemaAwareClass, ProvideMeta
{
    private array $meta = [];

    public function __construct(private readonly WeatherApi $api) {}

    public function __invoke(string $city, int $days = 1): array
    {
        $forecast = $this->api->forecast($city, $days)
            ?? throw new ToolExecutionException("Unknown city: $city");
        $this->meta = ['com.example/source' => $this->api->name()];

        return ['city' => $city, 'days' => $forecast];
    }

    public static function descriptor(): array
    {
        return [
            'name' => 'get_forecast',
            'description' => 'Daily forecast for up to 7 days',
            'inputSchema' => self::getInputSchema(),
            'outputSchema' => self::getOutputSchema(),
            'annotations' => new ToolAnnotations(readOnlyHint: true, openWorldHint: true),
        ];
    }

    public static function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'city' => ['type' => 'string', 'minLength' => 1],
                'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 7],
            ],
            'required' => ['city'],
            'additionalProperties' => false,
        ];
    }

    public static function getOutputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['city' => ['type' => 'string'], 'days' => ['type' => 'array']],
            'required' => ['city', 'days'],
        ];
    }

    public function getMeta(): array
    {
        return $this->meta;
    }
}
```

See also: [Rate limiting](rate-limiting.md) · [Multi-round-trip requests](multi-round-trip.md) ·
[Content & models](content-and-models.md)
