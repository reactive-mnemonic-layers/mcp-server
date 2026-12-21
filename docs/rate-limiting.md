# Rate limiting

`tools/call` can be rate limited. It is **off by default** and costs nothing until you
pass a `RateLimitGuard` to `ToolsProcedure`. The library decides *which* limit applies
and *which key* to count against. **You** provide the store that does the counting, so
you can use Redis, APCu, a database, or `symfony/rate-limiter`.

- [Quick setup](#quick-setup)
- [How the effective limit is chosen](#how-the-effective-limit-is-chosen)
- [Declaring limits](#declaring-limits)
- [`RateLimitConfig`](#ratelimitconfig)
- [The store (`RateLimiterStore`)](#the-store-ratelimiterstore)
- [Keys and scopes (`RateLimitKeyResolver`)](#keys-and-scopes-ratelimitkeyresolver)
- [What the client sees](#what-the-client-sees)
- [Unknown tool names and probing](#unknown-tool-names-and-probing)
- [Failures](#failures)

## Quick setup

```php
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\RateLimit\RateLimitConfig;
use Alcedo\Rml\McpServer\RateLimit\RateLimitGuard;
use Alcedo\Rml\McpServer\RateLimit\RateLimitScope;

$guard = new RateLimitGuard(new RedisFixedWindowStore($redis), new MyKeyResolver());
$toolsProcedure = new ToolsProcedure($tools, $guard, $logger);

// Optional: a server-wide default for tools that declare no limit of their own.
$server = new Server('weather', '1.0.0',
    defaultRateLimit: new RateLimitConfig(100, 'minute', scope: RateLimitScope::PER_CLIENT));
```

## How the effective limit is chosen

```mermaid
flowchart TD
    A[tools/call] --> G{RateLimitGuard<br/>configured?}
    G -- no --> RUN[Run the tool]
    G -- yes --> S{Tool implements<br/>SelfRateLimited?}
    S -- yes --> SC["$tool->checkRateLimit($context)<br/>(the tool decides everything, the store is not used)"]
    S -- no --> P{Tool implements<br/>ProvideRateLimit<br/>and returns a config?}
    P -- yes --> CFG[That config]
    P -- no / null --> AT{"#[RateLimit] on the class,<br/>a parent class or an interface?"}
    AT -- yes --> CFG
    AT -- no --> D{Server has a<br/>defaultRateLimit?}
    D -- yes --> CFG
    D -- no --> RUN
    CFG --> K["key = KeyResolver->resolve(context, config.scope)"]
    K --> C["status = Store->consume(key, config)"]
    SC --> ST{status.allowed?}
    C --> ST
    ST -- yes --> M["add com.alcedo-rml/rateLimit to the result _meta"] --> RUN
    ST -- no --> DENY["-31029 Rate limit exceeded"]
```

## Declaring limits

### 1. A static limit with the attribute

```php
use Alcedo\Rml\McpServer\RateLimit\RateLimit;
use Alcedo\Rml\McpServer\RateLimit\RateLimitPolicy;

#[RateLimit(10, 'minute')]
final class SearchTool { public function __invoke(string $q): array { /* … */ } }

#[RateLimit(limit: 100, interval: 3600, policy: RateLimitPolicy::TOKEN_BUCKET, burst: 20)]
abstract class ExpensiveTool {}   // inherited by subclasses

#[RateLimit(5, 'day')]
interface PaidTool {}             // inherited by every class that implements it
```

The attribute is looked up on the class first, then on its parent classes, then on its
interfaces in declaration order. The first one found wins. The result is cached per
class, up to 1000 classes. A misconfigured attribute, such as `#[RateLimit(0, 60)]`, makes
**every** call to that tool fail with `-32603` and logs the problem. The error is cached
as well.

The attribute also works for a static callable (`[ToolClass::class, 'run']` or
`ToolClass::run(...)`), because the guard reads it from the class.

### 2. A dynamic limit for each call: `ProvideRateLimit`

```php
use Alcedo\Rml\McpServer\Contract\ProvideRateLimit;
use Alcedo\Rml\McpServer\RateLimit\RateLimitConfig;
use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;

final class ReportTool implements ProvideRateLimit
{
    public function getRateLimit(RateLimitContext $context): ?RateLimitConfig
    {
        return ($context->arguments['format'] ?? 'csv') === 'pdf'
            ? new RateLimitConfig(5, 'hour')
            : null;   // null: fall back to the attribute, then the server default
    }

    public function __invoke(string $format = 'csv'): string { /* … */ }
}
```

This is also how one class can give **different tools** different limits: branch on
`$context->toolName`.

### 3. The tool decides itself: `SelfRateLimited`

```php
use Alcedo\Rml\McpServer\Contract\SelfRateLimited;
use Alcedo\Rml\McpServer\RateLimit\RateLimitStatus;

final class QuotaTool implements SelfRateLimited
{
    public function checkRateLimit(RateLimitContext $context): RateLimitStatus
    {
        $left = $this->quota->remainingFor($this->currentUser());

        return new RateLimitStatus(
            allowed: $left > 0,
            remaining: max(0, $left - 1),
            limit: $this->quota->limit(),
            retryAfterSeconds: $left > 0 ? 0 : 3600,
            resetAt: $this->quota->resetsAt(),
        );
    }
}
```

The store and the key resolver are **not** used for such a tool. A
`ToolExecutionException` thrown from `checkRateLimit()` or `getRateLimit()` becomes an
`isError` result with your message. A JSON-RPC `ErrorException` thrown there keeps its
code.

> If the tool also [reports progress](tools.md#reporting-progress), it runs on a copy of itself. A
> counter that it raises **while it runs** must then be in an object or store that it refers to,
> like `$this->quota` above. In a property of the tool, such as `$this->used++`, it would be lost,
> and the limit never reached. `checkRateLimit()` itself is called on the original.

### 4. The server default

`Server::$defaultRateLimit` applies to every tool that declares nothing.

## `RateLimitConfig`

```php
new RateLimitConfig(
    limit: 10,                                   // calls per window, at least 1
    interval: 'minute',                          // seconds (at least 1), or 'minute' | 'hour' | 'day'
    policy: RateLimitPolicy::FIXED_WINDOW,       // FIXED_WINDOW | SLIDING_WINDOW | TOKEN_BUCKET
    burst: null,                                 // extra allowance for TOKEN_BUCKET, at least 1
    scope: RateLimitScope::PER_TOOL_CLIENT,      // GLOBAL | PER_TOOL | PER_CLIENT | PER_TOOL_CLIENT | PER_IDENTITY
);
```

The constructor accepts the values a config file or an environment variable usually
contains. It throws a `ValidationException` for anything that is not a whole number:

| Input | Accepted? |
|-------|-----------|
| `10`, `10.0`, `"10"`, `" 10 "`, `"10.0"`, `"010"`, `"1e1"` | ✅ all mean 10 |
| `"Minute"`, `" HOUR "` | ✅ (case and spaces ignored) |
| `10.5`, `"10.5"`, `"10a"`, `true`, `0`, `-1`, `1e20` | ❌ |

The resulting properties are `limit`, `intervalSeconds`, `burst`, `policy` and `scope`.

`policy` and `burst` are **hints for your store**. The library does not count anything
itself.

## The store (`RateLimiterStore`)

```php
interface RateLimiterStore
{
    /** Count $tokens against $key and say whether the call may go ahead. */
    public function consume(string $key, RateLimitConfig $config, int $tokens = 1): RateLimitStatus;

    /** Report the current state without counting anything. */
    public function peek(string $key, RateLimitConfig $config): RateLimitStatus;
}
```

The guard only calls `consume()`. `peek()` is for your own code, for example a status
endpoint.

A fixed-window example with Redis:

```php
use Alcedo\Rml\McpServer\Contract\RateLimiterStore;
use Alcedo\Rml\McpServer\RateLimit\RateLimitConfig;
use Alcedo\Rml\McpServer\RateLimit\RateLimitStatus;

final class RedisFixedWindowStore implements RateLimiterStore
{
    public function __construct(private readonly \Redis $redis) {}

    public function consume(string $key, RateLimitConfig $config, int $tokens = 1): RateLimitStatus
    {
        [$bucket, $resetAt] = $this->bucket($key, $config);
        $used = $this->redis->incrBy($bucket, $tokens);
        $this->redis->expireAt($bucket, $resetAt);

        return $this->status($used, $config, $resetAt);
    }

    public function peek(string $key, RateLimitConfig $config): RateLimitStatus
    {
        [$bucket, $resetAt] = $this->bucket($key, $config);

        return $this->status((int) $this->redis->get($bucket), $config, $resetAt, counting: false);
    }

    private function bucket(string $key, RateLimitConfig $config): array
    {
        $window = intdiv(time(), $config->intervalSeconds);

        return ["rl:$key:$window", ($window + 1) * $config->intervalSeconds];
    }

    private function status(int $used, RateLimitConfig $config, int $resetAt, bool $counting = true): RateLimitStatus
    {
        $allowed = $counting ? $used <= $config->limit : $used < $config->limit;

        return new RateLimitStatus(
            allowed: $allowed,
            remaining: max(0, $config->limit - $used),
            limit: $config->limit,
            retryAfterSeconds: $allowed ? 0 : max(1, $resetAt - time()),
            resetAt: $resetAt,
        );
    }
}
```

To use `symfony/rate-limiter`, map the `RateLimitConfig` to a limiter factory
(`fixed_window`, `sliding_window` or `token_bucket`), call `consume($tokens)`, and convert
the `RateLimit` it returns into a `RateLimitStatus`.

## Keys and scopes (`RateLimitKeyResolver`)

The key decides **which calls share a counter**.

```php
interface RateLimitKeyResolver
{
    public function resolve(RateLimitContext $context, RateLimitScope $scope): string;
}
```

The library has **no notion of caller identity**: it has no sessions and no
authentication. That is why the default `ToolOnlyRateLimitKeyResolver` collapses
the scopes like this:

| Scope | Default key | Meaning with the default resolver |
|-------|-------------|-----------------------------------|
| `GLOBAL` | `global` | One budget for the whole server |
| `PER_TOOL`, `PER_CLIENT`, `PER_TOOL_CLIENT`, `PER_IDENTITY` | `tool:<name>` | **All callers share** one counter for each tool |
| any scope, for an unknown tool | `unknown-tool` | One shared bucket for every made-up name |

As soon as more than one client uses the server, you almost always want **your own
resolver**, which takes the identity from your authentication layer:

```php
use Alcedo\Rml\McpServer\Contract\RateLimitKeyResolver;
use Alcedo\Rml\McpServer\RateLimit\RateLimitContext;
use Alcedo\Rml\McpServer\RateLimit\RateLimitScope;

final class AuthenticatedKeyResolver implements RateLimitKeyResolver
{
    public function __construct(private readonly CurrentUser $user) {}

    public function resolve(RateLimitContext $context, RateLimitScope $scope): string
    {
        // NEVER use the tool name, the arguments or _meta of an unknown tool (see below).
        $tool = $context->toolExists ? $context->toolName : RateLimitContext::UNKNOWN_TOOL_SENTINEL;
        $who  = $this->user->id();   // from your own request-scoped service

        return match ($scope) {
            RateLimitScope::GLOBAL          => 'global',
            RateLimitScope::PER_TOOL        => "tool:$tool",
            RateLimitScope::PER_CLIENT,
            RateLimitScope::PER_IDENTITY    => "user:$who",
            RateLimitScope::PER_TOOL_CLIENT => "tool:$tool:user:$who",
        };
    }
}
```

`RateLimitContext` gives you `toolName`, `arguments`, `meta` (the request's `_meta`),
`toolExists`, and `argumentsHash()`, a SHA-256 of the arguments that never throws.

> `argumentsHash()` is **exact, not canonical**. A client can change its arguments to get
> a new counter, so never use it as the only part of a key that is meant to *limit* a
> client.

## What the client sees

An allowed call gets the remaining allowance in the result's `_meta`:

```json
"_meta": {
  "io.modelcontextprotocol/serverInfo": {"name": "calculator", "version": "1.0.0"},
  "com.alcedo-rml/rateLimit": {"remaining": 1, "limit": 2, "resetAt": 1795952220}
}
```

A denied call returns `-31029` (`McpErrorCodes::RATE_LIMITED`):

```json
{"code":-31029,"message":"Rate limit exceeded for tool \"add\"",
 "data":{"tool":"add","limit":2,"retryAfterSeconds":2,"resetAt":1795952220}}
```

Notes:

- The check runs **before** the input schema is validated. A call with invalid arguments
  still uses up allowance.
- The `_meta` entry is missing when the tool returns its own `Result`, and on errors.
- Tools cannot forge `com.alcedo-rml/rateLimit` through `ProvideMeta`. The reserved
  prefix is removed from what they contribute.

## Unknown tool names and probing

A call to a name that `get()` cannot resolve is **still rate limited**, against the
server default only. Otherwise sending made-up names would be a free way to flood the
server. The context is built with `RateLimitContext::forUnknownTool()` and has
`toolExists === false`. In that case the tool name, the arguments and `_meta` are all
attacker-controlled. **Your key resolver must not use any of them in the key**, or every
probe would get a fresh counter. `argumentsHash()` already returns the fixed sentinel in
this case.

If the limiter itself fails on this path (for example because the store is down), the
real resolution error, usually `Method not found`, is reported instead of masking it.

## Failures

| Failure | Result |
|---------|--------|
| The store or key resolver throws, including a bare `Error` | `-32603 Internal error`. The details are logged, or go to `error_log()` when no logger is configured. |
| A misconfigured `#[RateLimit]` | `-32603`, logged and cached |
| The tool's own `checkRateLimit()` or `getRateLimit()` throws | `ToolExecutionException`: an `isError` result. `ErrorException`: its code is kept. Anything else: `-32603`, logged to the configured logger only. |
