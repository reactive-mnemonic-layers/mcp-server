# Subscriptions & notifications

MCP servers tell clients about changes, such as a changed tool list or an updated
resource, through **notifications**. A client asks for them with `subscriptions/listen`,
which opens a stream that stays open. The library splits the work into two parts:

- **Emitting** a change: your code calls `NotificationEmitter::emit()` when something changes.
- **Delivering** it: every open subscription that asked for this change sends it to its client.

```mermaid
sequenceDiagram
    autonumber
    participant App as Your code (e.g. a tool)
    participant E as NotificationEmitter
    participant S as Subscription
    participant C as MCP client

    C->>S: subscriptions/listen (id 8) {toolsListChanged: true}
    S->>E: subscribe(filter)
    S-->>C: notifications/subscriptions/acknowledged
    App->>E: emit(Notification::toolsListChanged())
    S->>E: drain()
    S-->>C: notifications/tools/list_changed
    App->>E: emit(Notification::promptsListChanged())
    Note over E: Dropped: no subscription asked for it
    Note over S,C: Open until the client cancels or the server ends it
    S-->>C: response to request 8
```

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

`SubscriptionsProcedure` has these options:

| Parameter | Default | Meaning |
|-----------|---------|---------|
| `$supported` | all four | The notifications your code emits, by their names in the [filter](#the-filter) |
| `$pollIntervalMs` | `500` | How often an open subscription asks the emitter for new notifications |
| `$maxDurationMs` | `null` (never) | After how long the server ends a subscription. The client can subscribe again |
| `$logger` | `null` | Records failures of the emitter |

**Leave out of `$supported` what you never emit.** The server advertises the rest to
clients, as `listChanged` on `tools`, `prompts` and `resources`, and `subscribe` on
`resources`. A client that relies on it stops asking for changes itself.

```php
// Only the tool list ever changes:
new SubscriptionsProcedure($emitter, ['toolsListChanged']);
```

## The messages

```json
{"jsonrpc":"2.0","id":8,"method":"subscriptions/listen","params":{
  "notifications":{
    "toolsListChanged":true,
    "resourceSubscriptions":["file:///README.md"]
  },
  "_meta":{ ... }}}
```

The first message on the stream is the acknowledgment. Its `notifications` are those the
server agreed to send: what it does not advertise is left out.

```json
{"jsonrpc":"2.0","method":"notifications/subscriptions/acknowledged","params":{
  "_meta":{"io.modelcontextprotocol/subscriptionId":8},
  "notifications":{"toolsListChanged":true,"resourceSubscriptions":["file:///README.md"]}}}
```

Notifications follow as they are emitted. Every message carries the subscription's id, which
is the `id` of the `subscriptions/listen` request:

```json
{"jsonrpc":"2.0","method":"notifications/resources/updated","params":{
  "_meta":{"io.modelcontextprotocol/subscriptionId":8},"uri":"file:///README.md"}}
```

When the **server** ends the subscription, it sends the response to the request as the last
message:

```json
{"jsonrpc":"2.0","id":8,"result":{"resultType":"complete","_meta":{
  "io.modelcontextprotocol/serverInfo":{"name":"weather","version":"1.0.0"},
  "io.modelcontextprotocol/subscriptionId":8}}}
```

That happens after `$maxDurationMs`, when the emitter fails, and on stdio when the client
closes the server's input. Changes from before a subscription are not sent: a client learns
the current state from `tools/list` and the other methods.

### The filter

The filter (`Model\SubscriptionFilter`) is required and has these fields, all optional:

| Field | Matches |
|-------|---------|
| `toolsListChanged: true` | `notifications/tools/list_changed` |
| `promptsListChanged: true` | `notifications/prompts/list_changed` |
| `resourcesListChanged: true` | `notifications/resources/list_changed` |
| `resourceSubscriptions: [uri, …]` | `notifications/resources/updated` for exactly these URIs |

A boolean flag matches only when it is exactly `true`.

## Over stdio

`serve()` sends notifications while it waits for the next message, so a client can call
tools while its subscriptions are open. Several subscriptions can be open at once.

- The client ends one with `notifications/cancelled` and the request's `id`. Nothing more
  is sent for it.
- When the server ends one, the response is followed by `notifications/cancelled`, as the
  specification requires on stdio.
- While a tool runs, nothing else is sent. Its notifications follow its response.

> On Windows, PHP cannot wait for input on a pipe for a limited time. There, notifications
> are only sent when the next message arrives.

## Over HTTP

The response is a stream of Server-Sent Events (`Content-Type: text/event-stream`). A client
whose `Accept` header does not allow that gets `406`. The client ends the subscription by
closing the connection.

`handle()` returns at once. The events are produced while you **read the body** of
`$transport->getOutput()`, so your code must pass on each piece as it reads it:

```php
$body = $transport->getOutput()->getBody();
set_time_limit(0);
ini_set('zlib.output_compression', '0');    // before any output
while (ob_get_level() > 0) {
    ob_end_flush();          // an output buffer would hold the events back
}
while (!$body->eof()) {
    echo $body->read(8192);  // waits until there is something to send
    flush();
}
```

The same loop sends the [progress of tools](tools.md#reporting-progress).

Code that reads the whole body first, such as `echo $body`, never sends anything. In a
framework, run the same loop in its streamed response. In Symfony and Laravel:

```php
use Symfony\Component\HttpFoundation\StreamedResponse;

$response = $transport->getOutput();

return new StreamedResponse(function () use ($response): void {
    $body = $response->getBody();
    // the loop from above
}, $response->getStatusCode(), $response->getHeaders());
```

Do not rely on a PSR-7 bridge for this: Symfony's `HttpFoundationFactory` does not flush
after each piece, so small events would be held back.

In quiet periods the stream carries a comment every 15 seconds, the `$keepAliveMs` argument
of `HttpTransport`. It keeps proxies from closing the connection, and it is how PHP notices
that the client is gone. The transport calls `ignore_user_abort(true)` for a subscription, so
that your script is not stopped at that point: the loop above ends normally, and the emitter's
queue is closed.

**Every open subscription occupies a PHP worker.** With PHP-FPM, make sure that
`pm.max_children` leaves enough workers for other requests, and that
`request_terminate_timeout` does not cut subscriptions off. `$maxDurationMs` limits how long
one client can hold a worker. If clients open sessions, call `session_write_close()` first.

If you do not want this, pass no `SubscriptionsProcedure` to `McpProtocol`. The server then
does not advertise change notifications, and the method gives `-32601`.

## Writing your own emitter

`InMemoryNotificationEmitter` only works when the code that emits runs in the **same PHP
process** as the subscription, as in a stdio server. Under PHP-FPM, every request has its own
process, so a tool call never reaches the stream of another request. Implement
`Contract\NotificationEmitter` on top of shared storage instead, for example a database
table:

```php
use Alcedo\Rml\McpServer\Contract\NotificationEmitter;
use Alcedo\Rml\McpServer\Contract\NotificationQueue;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;

// CREATE TABLE mcp_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, method TEXT, params TEXT)
final class PdoNotificationEmitter implements NotificationEmitter
{
    public function __construct(private readonly \PDO $pdo) {}

    public function emit(Notification $notification): void
    {
        $this->pdo->prepare('INSERT INTO mcp_notifications (method, params) VALUES (?, ?)')
            ->execute([$notification->method(), json_encode($notification->params)]);
    }

    public function subscribe(SubscriptionFilter $filter): NotificationQueue
    {
        $last = (int) $this->pdo->query('SELECT MAX(id) FROM mcp_notifications')->fetchColumn();

        return new PdoNotificationQueue($this->pdo, $filter, $last);
    }
}

final class PdoNotificationQueue implements NotificationQueue
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly SubscriptionFilter $filter,
        private int $last,
    ) {}

    public function drain(): array
    {
        $rows = $this->pdo->prepare('SELECT id, method, params FROM mcp_notifications WHERE id > ? ORDER BY id');
        $rows->execute([$this->last]);

        $matching = [];
        foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $this->last = (int) $row['id'];
            $notification = new Notification($row['method'], json_decode($row['params'], true));
            if ($this->filter->matches($notification)) {
                $matching[] = $notification;
            }
        }

        return $matching;
    }

    public function close(): void {}
}
```

- Each subscription needs its **own queue**: every client must receive every notification it
  asked for. Here that is the last id each one has read.
- `drain()` must not block. It is called every `$pollIntervalMs`.
- Delete old rows from time to time, but keep them longer than the poll interval.
- Emit **after** the change is committed, outside its transaction. Otherwise clients may
  read the old state, and rows that become visible out of order can be missed.

If `drain()` throws, the exception is logged and the subscription ends, so that the client
can subscribe again.
