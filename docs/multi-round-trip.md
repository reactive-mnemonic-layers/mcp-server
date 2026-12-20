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
    Note over S: Did the client declare elicitation? If not: -32021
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
| `Prompt` (`prompts/get`) | ✅ always (`Prompt` implements the interface) | ✅ return it from `getInputRequests()` of a prompt that implements `ProvideInputRequests` |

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

## Example: a prompt that asks for input

A prompt has no method that returns a result, so it implements `Contract\ProvideInputRequests`.
`getInputRequests()` runs for every `prompts/get`, before `buildPromptMessages()`. Return the
input requests, or `null` to build the messages:

```php
use Alcedo\Rml\McpServer\Contract\ProvideInputRequests;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\ElicitRequest;
use Alcedo\Rml\McpServer\Result\InputRequestsResult;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use Alcedo\Rml\McpServer\Result\Prompt\PromptMessage;
use Alcedo\Rml\McpServer\Role;

final class ReleaseNotesPrompt extends Prompt implements ProvideInputRequests
{
    public function __construct()
    {
        parent::__construct('release_notes', messages: [
            new PromptMessage(Role::User, 'Write release notes for {audience}.'),
        ]);
    }

    public function getInputRequests(array $arguments): ?InputRequestsResult
    {
        if ($this->audience() !== null) {
            return null;
        }

        return new InputRequestsResult([
            'audience' => ElicitRequest::form('Who will read the notes?', [
                'type' => 'object',
                'properties' => ['audience' => ['type' => 'string']],
                'required' => ['audience'],
            ]),
        ], '');
    }

    public function buildPromptMessages(array $arguments, ?Annotations $annotations = null): void
    {
        parent::buildPromptMessages(['audience' => $this->audience()] + $arguments, $annotations);
    }

    private function audience(): ?string
    {
        $answer = $this->getInputResponses()['audience'] ?? null;
        if (($answer['action'] ?? null) !== 'accept') {
            return $answer === null ? null : 'everyone';   // the user declined: use a default
        }

        return (string) ($answer['content']['audience'] ?? 'everyone');
    }
}
```

The arguments are not checked yet when `getInputRequests()` runs, so a prompt can also ask for a
required argument that is missing. It then has to add the answer to the arguments in
`buildPromptMessages()`, as above.

## Elicitation requests

`Model\ElicitRequest` builds the `elicitation/create` input requests:

| Factory | Use |
|---------|-----|
| `ElicitRequest::form(string $message, array $requestedSchema)` | Ask for structured data. The schema must be a JSON Schema object (`type: object`). |
| `ElicitRequest::url(string $message, string $url)` | Send the user to a URL, for example for an OAuth flow or a payment page. The URL must not be empty. |

You can also write an input request as an array, for the other two methods MCP defines:
`sampling/createMessage` and `roots/list`. Both are deprecated in MCP.

`inputRequests` is a map from **your** keys (such as `confirm`) to requests. The client
answers with the same keys in `inputResponses`.

`InputRequestsResult` needs input requests, a `requestState`, or both. With neither it throws
an `InvalidInputRequestsException`.

## What the client can do

A client declares in the `_meta` of every request which input it can give. The server must not
ask for anything else, so the library checks the result of your tool, prompt or resources container
before it is sent:

| Input request | Capability it needs |
|---------------|---------------------|
| `elicitation/create` in `form` mode, or without a `mode` | `elicitation.form`, or an `elicitation` without any mode |
| `elicitation/create` in `url` mode | `elicitation.url` |
| `sampling/createMessage` | `sampling`, and `sampling.tools` if it has `tools` or a `toolChoice` |
| `roots/list` | `roots` |

The check leaves `includeContext` of a sampling request to you: MCP advises against using it
unless the client declared `sampling.context`, but does not forbid it.

If one is missing, the client gets this error, over HTTP with status `400`:

```json
{"code":-32021,
 "message":"Server requires client capabilities that were not declared: elicitation (url)",
 "data":{"requiredCapabilities":{"elicitation":{"url":{}}}}}
```

Any other method or mode, or missing `params`, is a mistake in your code. The client gets `-32603`, and the log says
which request it was.

The check runs **after** your code. If your tool changes something before it asks for input, or
if it can do without the input, look at the capabilities yourself. `Contract\RequireMeta`
gives you the `_meta`:

```php
use Alcedo\Rml\McpServer\Contract\RequireMeta;
use Alcedo\Rml\McpServer\Model\ClientCapabilities;
use Alcedo\Rml\McpServer\Model\RequestMetaAwareTrait;

final class ExportTool implements RequireMeta
{
    use RequestMetaAwareTrait;        // setMeta/getRequestMeta

    public function __invoke(string $report): InputRequestsResult|string
    {
        $client = ClientCapabilities::fromMeta($this->getRequestMeta());
        if (!$client->supports('elicitation', 'form')) {
            return $this->export($report, format: 'pdf');   // a sensible default
        }

        // ... ask for the format
    }
}
```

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

If your server handles several requests at once in one process, another client's call could
overwrite the state too early. See
[Several requests in one process](transports.md#several-requests-in-one-process).
