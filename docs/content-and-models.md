# Content & models

Every value that goes over the wire is built from small classes that validate
themselves. Most are `readonly`, and their constructors throw
`Exception\ValidationException` on invalid input. That way a malformed value fails where
it is created and does not reach the client.

- [Content blocks](#content-blocks)
- [Annotations](#annotations)
- [Icons](#icons)
- [Result objects](#result-objects)
- [`_meta` and the reserved namespace](#_meta-and-the-reserved-namespace)
- [Caching hints](#caching-hints)

## Content blocks

All content blocks implement `Model\Content\ContentBlock`. Tools return them, and prompt
messages contain them.

```mermaid
classDiagram
    direction LR
    class ContentBlock {
        <<interface>>
        +type() string
        +outputParameters() array
        +build(template, arguments, annotations)$ ContentBlock
        +jsonSerialize() array
    }
    class TextContent {
        -text: string
    }
    class ImageContent {
        -data: base64
        -mimeType: image/*
    }
    class AudioContent {
        -data: base64
        -mimeType: audio/*
    }
    class EmbeddedResource {
        -resource: ResourceContents
    }
    class ResourceLink {
        -uri
        -name
        -title
        -description
        -mimeType
        -size
    }
    class ResourceContents {
        <<abstract>>
        #uri
        #mimeType
    }
    class TextResourceContents {
        -text
    }
    class BlobResourceContents {
        -blob: base64
    }

    ContentBlock <|.. TextContent
    ContentBlock <|.. ImageContent
    ContentBlock <|.. AudioContent
    ContentBlock <|.. EmbeddedResource
    ContentBlock <|.. ResourceLink
    EmbeddedResource o-- ResourceContents
    ResourceContents <|-- TextResourceContents
    ResourceContents <|-- BlobResourceContents
```

| Class | Wire `type` | Constructor | Validation |
|-------|-------------|-------------|------------|
| `TextContent` | `text` | `(string $text, ?Annotations $a = null, array $meta = [])` | none |
| `ImageContent` | `image` | `(string $base64, string $mimeType, ?Annotations, array $meta)` | valid base64, `image/*` |
| `AudioContent` | `audio` | `(string $base64, string $mimeType, ?Annotations, array $meta)` | valid base64, `audio/*` |
| `EmbeddedResource` | `resource` | `(ResourceContents $resource, ?Annotations, array $meta)` | as `ResourceContents` |
| `ResourceLink` | `resource_link` | `(uri, name, ?title, ?description, ?mimeType, ?int size, ?Annotations, array $meta)` | URI scheme, non-empty name, size ≥ 0 |

```php
use Alcedo\Rml\McpServer\Model\Content\{TextContent, ImageContent, EmbeddedResource, ResourceLink};
use Alcedo\Rml\McpServer\Model\Resource\TextResourceContents;
use Alcedo\Rml\McpServer\Result\Tool\Tool;

return new Tool('complete', [
    new TextContent('Here is the chart and the data it was built from'),
    new ImageContent(base64_encode($png), 'image/png'),
    new EmbeddedResource(new TextResourceContents('file:///data.csv', $csv, 'text/csv')),
    new ResourceLink('file:///full-report.pdf', 'full-report', mimeType: 'application/pdf'),
]);
```

`meta` is serialized as `_meta` on the block. `ContentTypes` is the enum that prompt
messages use to choose a block class (`TEXT`, `IMAGE`, `AUDIO`, `EMBEDDED_RESOURCE`,
`RESOURCE_LINK`).

## Annotations

`Model\Annotations` gives the client hints about a content block or a resource:

```php
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Role;

new Annotations(
    audience: [Role::User],                 // Role::User and/or Role::Assistant
    priority: 0.8,                          // 0.0–1.0
    lastModified: '2026-11-29T10:00:00Z',   // any string that DateTimeImmutable can parse
);
// {"audience":["user"],"priority":0.8,"lastModified":"2026-11-29T10:00:00Z"}
```

Tools have their own annotation type, `Result\Tool\ToolAnnotations` (`title`,
`readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`). See [Tools](tools.md).

## Icons

```php
use Alcedo\Rml\McpServer\Model\Icon;

new Icon('https://example.com/icon.png', 'image/png', ['48x48', '96x96'], theme: 'dark');
new Icon('data:image/svg+xml;base64,PHN2Zy8+');
```

`src` must be an `http(s)://` or `data:` URI. Icons can be used on tool descriptors,
`Prompt`, `Resource` and `ResourceTemplate`.

## Result objects

Every successful response body is a `Result\Result`. It serializes as
`{"resultType": …, "_meta": …?, …properties()}`.

```mermaid
classDiagram
    class Result {
        <<abstract>>
        #resultType: string
        #meta: array
        +properties()* array
        +meta() array
        +jsonSerialize() array
    }
    class ListAwareCachedResult {
        <<abstract>>
        items
        nextCursor
        ttlMs
        cacheScope
    }
    Result <|-- ServerResult
    Result <|-- Tool
    Result <|-- ListToolsResult
    Result <|-- GetPromptResult
    Result <|-- ReadResourceResult
    Result <|-- CompleteResult
    Result <|-- InputRequestsResult
    Result <|-- SubscriptionsListenResult
    Result <|-- ListAwareCachedResult
    ListAwareCachedResult <|-- ListPromptsResult
    ListAwareCachedResult <|-- ListResourceResult
    ListAwareCachedResult <|-- ListResourceTemplatesResult
```

| Result | Produced by | `resultType` |
|--------|-------------|--------------|
| `ServerResult` | `server/discover` | `complete` |
| `Tool\ListToolsResult` | `tools/list` | `complete` |
| `Tool\Tool` | `tools/call` | `complete` |
| `Prompt\ListPromptsResult`, `Prompt\GetPromptResult` | `prompts/*` | `complete` |
| `Resource\ListResourceResult`, `ListResourceTemplatesResult`, `ReadResourceResult` | `resources/*` | `complete` |
| `CompleteResult` | `completion/complete` | `complete` |
| `SubscriptionsListenResult` | `subscriptions/listen` | `complete` |
| `InputRequestsResult` | returned by your tool or resources container | `input_required` |

A tool or a resources container can return any `Result`, including your own subclass. It
is sent exactly as built.

> Pass everything after the first two constructor arguments of a result **by name**. The
> optional parameters differ between the result classes (some have caching hints before
> `meta`, some do not), and new ones may be added before `meta`:
>
> ```php
> new ReadResourceResult('complete', $contents, ttlMs: 60_000, cacheScope: 'private', meta: $meta);
> ```

## `_meta` and the reserved namespace

`_meta` is MCP's extension point. Keys use a reverse-DNS prefix:

| Prefix | Owner | Examples |
|--------|-------|----------|
| `io.modelcontextprotocol/` | The MCP specification | `protocolVersion`, `clientCapabilities`, `clientInfo`, `serverInfo`, `subscriptionId` |
| `com.alcedo-rml/` | **This library** (`Model\ReservedMetaNamespace::PREFIX`) | `rateLimit`, `pendingNotifications` |
| anything else, e.g. `com.example/` | You | – |

`_meta` in a result is put together in this order:

1. The server's `meta()`: `io.modelcontextprotocol/serverInfo`.
2. Entries the library adds, such as `com.alcedo-rml/rateLimit`.
3. Entries contributed by the primitive (`ProvideMeta::getMeta()` or `Prompt` meta). These
   **never overwrite** existing keys, and **every** key that starts with `com.alcedo-rml/`
   (matched without regard to case) is removed first.

Rule 3 means that a tool cannot fake library data such as the rate-limit allowance.
The exception: a primitive that returns its own `Result` controls its whole response,
`_meta` included.

## Caching hints

`Model\Server`, `ListToolsResult`, `ReadResourceResult` and the `ListAwareCachedResult`
subclasses carry `ttlMs` and `cacheScope` (default `0` and `"public"`), as the
specification requires for every `CacheableResult`. These are hints that tell
clients how long they may cache a discovery, list or read response. The library itself caches
nothing.

The values are validated when the model is built, through `Utility\Cache`: `ttlMs` must be
zero or positive and `cacheScope` must be exactly `"public"` or `"private"` (`Cache::SCOPES`).
Anything else throws a `ValidationException` from the constructor, instead of producing a
response that spec-validating clients reject.

A resources container sets the hints of the `resources/*` results by implementing
`Contract\ProvideCacheHints`. See [Resources → Caching hints](resources.md#caching-hints).
