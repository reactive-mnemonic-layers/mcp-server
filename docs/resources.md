# Resources

Resources are pieces of data, such as files, database records or API responses, that a
client can read by URI and add to the model's context.

| Method | Purpose |
|--------|---------|
| `resources/list` | Lists concrete resources. |
| `resources/templates/list` | Lists URI templates (RFC 6570), such as `file:///{path}`. |
| `resources/read` | Returns the contents of one URI. |

You provide resources by implementing `Repository\ResourcesContainer` and passing it to
`Procedures\ResourcesProcedure`.

## The `ResourcesContainer` interface

```php
namespace Alcedo\Rml\McpServer\Repository;

interface ResourcesContainer
{
    /** @return Resource[] */
    public function list(string $cursor = ''): array;

    /** @return ResourceContents[]|Result */
    public function read(string $uri): array|Result;

    /** @return ResourceTemplate[] */
    public function listTemplates(string $cursor = ''): array;
}
```

Unlike the tools and prompts containers, this interface does **not** extend PSR-11.

## Example

```php
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\McpErrorCodes;
use Alcedo\Rml\McpServer\Model\Resource\BlobResourceContents;
use Alcedo\Rml\McpServer\Model\Resource\TextResourceContents;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Result\Resource\Resource;
use Alcedo\Rml\McpServer\Result\Resource\ResourceTemplate;

final class DocsResources implements ResourcesContainer
{
    public function __construct(private readonly string $root) {}

    public function list(string $cursor = ''): array
    {
        return [
            new Resource('file:///README.md', 'readme', 'Project README', 'Start here', 'text/markdown'),
            new Resource('file:///logo.png', 'logo', mimeType: 'image/png', size: filesize("$this->root/logo.png")),
        ];
    }

    public function listTemplates(string $cursor = ''): array
    {
        return [
            new ResourceTemplate('file:///{path}', 'docs-file', 'Documentation file', mimeType: 'text/markdown'),
        ];
    }

    public function read(string $uri): array
    {
        $path = $this->root . '/' . basename(parse_url($uri, PHP_URL_PATH) ?? '');
        if (!is_file($path)) {
            throw new ErrorException('Not found', McpErrorCodes::RESOURCE_NOT_FOUND->value, data: ['uri' => $uri]);
        }

        return str_ends_with($path, '.png')
            ? [new BlobResourceContents($uri, base64_encode(file_get_contents($path)), 'image/png')]
            : [new TextResourceContents($uri, file_get_contents($path), 'text/markdown')];
    }
}
```

`resources/read` with `{"uri":"file:///README.md"}`:

```json
{"resultType":"complete",
 "_meta":{"io.modelcontextprotocol/serverInfo":{"name":"default","version":"1.0.0"}},
 "contents":[{"uri":"file:///README.md","mimeType":"text/markdown","text":"# My project…"}],
 "ttlMs":0,"cacheScope":"public"}
```

## Models

| Class | Purpose | Validation |
|-------|---------|------------|
| `Result\Resource\Resource` | An entry in `resources/list`: `uri`, `name`, `title`, `description`, `mimeType`, `size`, `annotations`, `icons` | The URI must have a scheme, the name must not be empty, the size must be ≥ 0, and icons must be `Icon` |
| `Result\Resource\ResourceTemplate` | An entry in `resources/templates/list`: `uriTemplate`, `name`, … | The template must contain at least one `{variable}` |
| `Model\Resource\TextResourceContents` | Text contents: `uri`, `text`, `mimeType` | The URI must have a scheme |
| `Model\Resource\BlobResourceContents` | Binary contents: `uri`, `blob` (base64), `mimeType` | The blob must be valid, non-empty base64 |

`ResourceContents::create(['uri' => …, 'mimeType' => …, 'text' | 'blob' => …])` builds the
right subclass from an array. `getUrlPart('host')` and the other `parse_url()` keys give
access to the parts of the URI.

## Errors

| `read()` throws | The client receives |
|-----------------|---------------------|
| `ErrorException` with `McpErrorCodes::RESOURCE_NOT_FOUND` (`-32002`) | `-32002 "Resource not found"`, data `{"uri": …}`. Logged at `info`. |
| `ErrorException` with another code | The **code** is kept and the message is replaced. Logged at `warning`. |
| `ValidationException` | `-32602 Invalid params`, data `{"uri": …}`, without the message |
| Returns entries that are not `ResourceContents` | `-32603 Internal error`. Logged at `error`. |

```json
{"jsonrpc":"2.0","id":6,"error":{"code":-32002,"message":"Resource not found","data":{"uri":"file:///nope.txt"}}}
```

What `list()` and `listTemplates()` throw is translated the same way, with
`{"cursor": …}` as the data: an `ErrorException` keeps only its code, and a
`ValidationException` gives `-32602 Invalid params` without its message.

## Contributing `_meta` and multi-round-trip reads

To set the caching hints of the results, see [Caching hints](#caching-hints).

- If the **container** implements `Contract\ProvideMeta`, its `getMeta()` is merged into the
  `resources/read` result. Keys under `com.alcedo-rml/` are removed.
- If it implements `Contract\MultiRoundTripRequest` and/or `Contract\RequireMeta`, it
  receives `requestState`, `inputResponses` and `_meta` before `read()` runs. `read()` can
  then return a `Result`, such as an `InputRequestsResult` that asks the client for input.
  That result is sent as is. See [Multi-round-trip requests](multi-round-trip.md).

## Caching hints

`resources/list`, `resources/templates/list` and `resources/read` results always carry
`ttlMs` and `cacheScope`, as the specification requires. They default to `0` (treat as
immediately stale) and `"public"`. To set them, have the container implement
`Contract\ProvideCacheHints`:

```php
use Alcedo\Rml\McpServer\Contract\ProvideCacheHints;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Utility\Cache;

final class DocsContainer implements ResourcesContainer, ProvideCacheHints
{
    // list(), read(), listTemplates() ...

    public function getCacheHints(string $method, array $params): ?Cache
    {
        return match ($method) {
            // Static files, the same for every caller: cache for 10 minutes, shared caches too.
            'resources/read' => str_starts_with($params['uri'], 'file:///public/')
                ? new Cache(600_000, 'public')
                // Content that depends on the caller: never in a shared cache.
                : new Cache(60_000, 'private'),
            default => null, // the defaults: 0, "public"
        };
    }
}
```

| `$method` | `$params` |
|-----------|-----------|
| `resources/read` | `['uri' => …]` |
| `resources/list` | `['cursor' => …]` (`''` for the first page) |
| `resources/templates/list` | `['cursor' => …]` |

- `getCacheHints()` runs once per request, **after** the container produced the result
  data. It does not run when `read()` throws, or when `read()` returns its own `Result`,
  which is sent with the hints it was built with.
- Return `null` to keep the defaults.
- **Use `"private"` for anything that depends on the caller** (user, tenant, access token).
  `"public"` allows shared caches such as gateways and proxies to serve the response
  across authorization contexts.
- The hints are the server's decision, so a failing `getCacheHints()` is a server-side
  fault. A `ValidationException`, such as from `new Cache(-1, 'public')`, gives
  `-32603 Internal error` and is logged at `error`. An `ErrorException` keeps only its code,
  as in `read()`, and is logged at `warning`.

## Resource notifications

To tell subscribed clients that a resource changed, emit
`Notification::resourceUpdated($uri)` or `Notification::resourcesListChanged()` through
your `NotificationEmitter`. See [Subscriptions & notifications](subscriptions.md).
