# Multi-round-trip requests

Sometimes a tool needs more input before it can finish: a confirmation before a
destructive action, a missing parameter, or an OAuth login. In MCP `2026-07-28`, the
server **pauses** the request and returns an `input_required` result. The client
collects the answers (for example by showing a form) and sends the **same request again**
with the answers and an opaque `requestState`.

```mermaid
sequenceDiagram
    autonumber
    participant C as Client
    participant S as McpServer / ToolsProcedure
    participant T as Tool (MultiRoundTripRequest)

    C->>S: tools/call {name: "delete_file", arguments: {path}}
    S->>T: setInputResponses([]), setRequestState("")
    S->>T: __invoke(path)
    T-->>S: InputRequestsResult({confirm: ElicitRequest::form(...)}, "delete:/tmp/a")
    S-->>C: resultType: "input_required", inputRequests, requestState
    Note over C: The user answers the form
    C->>S: tools/call {..., requestState: "delete:/tmp/a", inputResponses: {confirm: {...}}}
    S->>T: setInputResponses({confirm}), setRequestState("delete:/tmp/a")
    S->>T: __invoke(path)
    T-->>S: "Deleted /tmp/a"
    S-->>C: resultType: "complete", content: [...]
```

## Which primitives support it

| Primitive | Receives the state | Can return `InputRequestsResult` |
|-----------|--------------------|----------------------------------|
| Tool object (`tools/call`) | ✅ when it implements `MultiRoundTripRequest` | ✅ return it from the tool |
| Resources container (`resources/read`) | ✅ when it implements `MultiRoundTripRequest` | ✅ return it from `read()` |
| `Prompt` (`prompts/get`) | ✅ always (`Prompt` implements the interface) | ❌ `prompts/get` always returns `GetPromptResult` |

`requestState`, `inputResponses` and `_meta` (through `RequireMeta`) are set **before**
the primitive runs. For tools they are set even before the rate-limit check, so a
self-rate-limited tool can recognise its own continuations.

## Example: a confirmation step

```php
use Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest;
use Alcedo\Rml\McpServer\Model\ElicitRequest;
use Alcedo\Rml\McpServer\Model\MultiRoundTripRequestTrait;
use Alcedo\Rml\McpServer\Result\InputRequestsResult;

final class DeleteFileTool implements MultiRoundTripRequest
{
    use MultiRoundTripRequestTrait;   // setRequestState/getRequestState, setInputResponses/getInputResponses

    public function __invoke(string $path): InputRequestsResult|string
    {
        $answer = $this->getInputResponses()['confirm'] ?? null;

        if ($answer === null) {
            return new InputRequestsResult(
                inputRequests: [
                    'confirm' => ElicitRequest::form("Really delete $path?", [
                        'type' => 'object',
                        'properties' => ['ok' => ['type' => 'boolean', 'title' => 'Delete']],
                        'required' => ['ok'],
                    ]),
                ],
                requestState: 'delete:' . $path,
            );
        }

        if (($answer['content']['ok'] ?? false) !== true) {
            return 'Cancelled';
        }

        unlink($path);

        return "Deleted $path";
    }
}
```

The first call returns:

```json
{"resultType":"input_required",
 "inputRequests":{"confirm":{"method":"elicitation/create","params":{
   "mode":"form","message":"Really delete /tmp/a?",
   "requestedSchema":{"type":"object","properties":{"ok":{"type":"boolean","title":"Delete"}},"required":["ok"]}}}},
 "requestState":"delete:/tmp/a"}
```

The client then sends the request again:

```json
{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{
  "name":"delete_file","arguments":{"path":"/tmp/a"},
  "requestState":"delete:/tmp/a",
  "inputResponses":{"confirm":{"action":"accept","content":{"ok":true}}},
  "_meta":{ ... }}}
```

## Elicitation requests

`Model\ElicitRequest` builds the `elicitation/create` input requests:

| Factory | Use |
|---------|-----|
| `ElicitRequest::form(string $message, array $requestedSchema)` | Ask for structured data. The schema must be a JSON Schema object (`type: object`). |
| `ElicitRequest::url(string $message, string $url)` | Send the user to a URL, for example for an OAuth flow or a payment page. The URL must not be empty. |

`inputRequests` is a map from **your** keys (such as `confirm`) to requests. The client
answers with the same keys in `inputResponses`.

## Security: `requestState` comes from the client

The client sends `requestState` back, and it can change it. **Never trust it**:

- Do not put authorisation decisions or secrets in it as plain text. Sign it (HMAC) or
  encrypt it, or store the real state on the server and send only a random id.
- Check it against the current arguments. In the example above, a client could send
  `delete:/etc/passwd` together with a different `path` argument.
- The rate limiter counts **every** call, continuations included. Otherwise a made-up
  `requestState` could be used to get around the limit.

## State on shared instances

If your container returns the same tool instance for every call, the state from the
previous call stays on the object until the next call overwrites it. Read the state
only while the tool runs, and do not keep it anywhere else.
