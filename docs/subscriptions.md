# Subscriptions & notifications

MCP servers tell clients about changes, such as a changed tool list or an updated
resource, through **notifications**. The library splits this into two parts:

- **Recording** a change: your code calls `NotificationEmitter::emit()` when something changes.
- **Delivering** it: the client calls `subscriptions/listen`, and the library returns the
  notifications recorded so far that match the client's filter.

```mermaid
sequenceDiagram
    autonumber
    participant App as Your code (e.g. admin action)
    participant E as NotificationEmitter
    participant C as MCP client
    participant S as SubscriptionsProcedure

    App->>E: emit(Notification::toolsListChanged())
    App->>E: emit(Notification::resourceUpdated("file:///a.md"))
    C->>S: subscriptions/listen {notifications: {toolsListChanged: true}}
    S->>E: drain(filter)
    E-->>S: [tools/list_changed]
    S-->>C: result: subscriptionId + acknowledged + pending notifications
    Note over E: resources/updated stays queued (the client did not subscribe to it)
```

## Polling, not push

The `2026-07-28` specification describes `subscriptions/listen` as a long-lived stream.
**This library's transports have no persistent streams.** Each `subscriptions/listen`
call:

1. acknowledges the filter (`notifications/subscriptions/acknowledged`),
2. **drains** the matching notifications from the emitter, which removes them, and
3. answers right away, with the notifications in the result's `_meta`.

A client that wants updates calls `subscriptions/listen` again from time to time. For the
same reason, the `tools`, `prompts` and `resources` capabilities do not advertise
`listChanged`.

## Wiring

```php
use Alcedo\Rml\McpServer\Notification\InMemoryNotificationEmitter;
use Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure;

$emitter = new InMemoryNotificationEmitter();
$subscriptionsProcedure = new SubscriptionsProcedure($emitter);

// Pass it as the 6th argument of McpProtocol, and register it in the service container:
$protocol = new McpProtocol($serverP, $toolsP, $promptsP, $resourcesP, $services, $subscriptionsProcedure);
```

Emit notifications from the code that makes the change:

```php
use Alcedo\Rml\McpServer\Model\Notification;

$emitter->emit(Notification::toolsListChanged());
$emitter->emit(Notification::promptsListChanged());
$emitter->emit(Notification::resourcesListChanged());
$emitter->emit(Notification::resourceUpdated('file:///README.md'));
```

## The request and the result

```json
{"jsonrpc":"2.0","id":8,"method":"subscriptions/listen","params":{
  "notifications":{
    "toolsListChanged":true,
    "resourceSubscriptions":["file:///README.md"]
  },
  "_meta":{ ... }}}
```

```json
{"jsonrpc":"2.0","id":8,"result":{
  "resultType":"complete",
  "_meta":{
    "io.modelcontextprotocol/subscriptionId":1,
    "com.alcedo-rml/pendingNotifications":[
      {"jsonrpc":"2.0","method":"notifications/subscriptions/acknowledged",
       "params":{"notifications":{"toolsListChanged":true,"resourceSubscriptions":["file:///README.md"]}}},
      {"jsonrpc":"2.0","method":"notifications/tools/list_changed"},
      {"jsonrpc":"2.0","method":"notifications/resources/updated","params":{"uri":"file:///README.md"}}
    ]}}}
```

The filter (`Model\SubscriptionFilter`) has these fields:

| Field | Matches |
|-------|---------|
| `toolsListChanged: true` | `notifications/tools/list_changed` |
| `promptsListChanged: true` | `notifications/prompts/list_changed` |
| `resourcesListChanged: true` | `notifications/resources/list_changed` |
| `resourceSubscriptions: [uri, …]` | `notifications/resources/updated` for exactly these URIs |

A boolean flag matches only when it is exactly `true`.

## Writing your own emitter

`InMemoryNotificationEmitter` keeps its queue in memory. That only works when the code
that emits and the `subscriptions/listen` call run in the **same PHP process**, for
example a long-running stdio server. Under PHP-FPM, where every HTTP request is a new
process, implement `Contract\NotificationEmitter` on top of shared storage:

```php
use Alcedo\Rml\McpServer\Contract\NotificationEmitter;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;

final class RedisNotificationEmitter implements NotificationEmitter
{
    public function __construct(private readonly \Redis $redis, private readonly string $key = 'mcp:notifications') {}

    public function emit(Notification $notification): void
    {
        $this->redis->rPush($this->key, json_encode([$notification->method, $notification->params]));
    }

    public function drain(SubscriptionFilter $filter): array
    {
        $matching = [];
        $keep = [];
        foreach ($this->redis->lRange($this->key, 0, -1) as $raw) {
            [$method, $params] = json_decode($raw, true);
            $n = new Notification($method, $params);
            $this->matches($n, $filter) ? $matching[] = $n : $keep[] = $raw;
        }
        // Not atomic: use a Lua script or MULTI for production.
        $this->redis->del($this->key);
        $keep && $this->redis->rPush($this->key, ...$keep);

        return $matching;
    }

    private function matches(Notification $n, SubscriptionFilter $f): bool
    {
        return match ($n->method()) {
            'notifications/tools/list_changed'     => $f->toolsListChanged,
            'notifications/prompts/list_changed'   => $f->promptsListChanged,
            'notifications/resources/list_changed' => $f->resourcesListChanged,
            'notifications/resources/updated'      => $f->subscribesToResource((string) ($n->params['uri'] ?? '')),
            default => false,
        };
    }
}
```

> `drain()` **removes** what it returns, so one queue is shared by all clients: the first
> client that listens receives each notification. If several clients each need every
> notification, keep one queue per subscriber, for example keyed by a client id that you
> read from the request's `_meta` or from your authentication layer.

The subscription id in the result counts up from `1` in each `SubscriptionsProcedure`
instance. It restarts with every new process.
