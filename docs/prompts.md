# Prompts

Prompts are reusable message templates that a client can show to the user (for
example as slash commands) and fill in with arguments.

| Method | Purpose |
|--------|---------|
| `prompts/list` | Lists the prompts with their arguments. |
| `prompts/get` | Fills a prompt with arguments and returns its messages. |

You provide prompts by implementing `Repository\PromptsContainer` and passing it to
`Procedures\PromptsProcedure`.

- [The `PromptsContainer` interface](#the-promptscontainer-interface)
- [Defining a prompt](#defining-a-prompt)
- [Message templates and content types](#message-templates-and-content-types)
- [Required arguments](#required-arguments)
- [Unknown prompt names](#unknown-prompt-names)
- [Errors from `list()`](#errors-from-list)
- [Custom prompts](#custom-prompts)
- [`_meta` on prompts](#_meta-on-prompts)

## The `PromptsContainer` interface

```php
namespace Alcedo\Rml\McpServer\Repository;

interface PromptsContainer extends \Psr\Container\ContainerInterface
{
    /** @return Prompt[] */
    public function list(string $cursor = ''): array;

    // get(string $id): Prompt   and   has(string $id): bool   from PSR-11
}
```

## Defining a prompt

```php
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use Alcedo\Rml\McpServer\Result\Prompt\PromptArgument;
use Alcedo\Rml\McpServer\Result\Prompt\PromptMessage;
use Alcedo\Rml\McpServer\Role;

$codeReview = new Prompt(
    name: 'code_review',                       // letters, digits, "_" and "-" only
    title: 'Code review',
    description: 'Reviews a piece of code',
    arguments: [
        new PromptArgument('code', 'Code', 'The code to review', required: true),
        new PromptArgument('language', 'Language', 'Programming language'),
    ],
    messages: [
        new PromptMessage(Role::Assistant, 'You are a meticulous {language} reviewer.'),
        new PromptMessage(Role::User, "Please review this code:\n\n{code}"),
    ],
);
```

A minimal container:

```php
use Alcedo\Rml\McpServer\Repository\PromptsContainer;

final class Prompts implements PromptsContainer
{
    /** @var array<string, Prompt> */
    private array $prompts;

    public function __construct(Prompt ...$prompts)
    {
        foreach ($prompts as $prompt) {
            $this->prompts[$prompt->name] = $prompt;
        }
    }

    public function list(string $cursor = ''): array { return array_values($this->prompts); }
    public function has(string $id): bool { return isset($this->prompts[$id]); }
    public function get(string $id): Prompt
    {
        return $this->prompts[$id] ?? throw new \Alcedo\Rml\JsonRpc\Exception\ErrorException(
            'Unknown prompt', \Alcedo\Rml\JsonRpc\DTO\ErrorCodes::INVALID_PARAMS->value
        );
    }
}
```

`prompts/list` returns the definitions without their messages:

```json
{"resultType":"complete","prompts":[{"name":"code_review","title":"Code review",
  "description":"Reviews a piece of code","arguments":[
    {"name":"code","title":"Code","description":"The code to review","required":true},
    {"name":"language","title":"Language","description":"Programming language","required":false}]}],
 "ttlMs":0,"cacheScope":"public"}
```

`prompts/get` with `{"name":"code_review","arguments":{"code":"echo 1;","language":"PHP"}}`:

```json
{"resultType":"complete",
 "_meta":{"io.modelcontextprotocol/serverInfo":{"name":"default","version":"1.0.0"}},
 "messages":[
   {"role":"assistant","content":{"type":"text","text":"You are a meticulous PHP reviewer."}},
   {"role":"user","content":{"type":"text","text":"Please review this code:\n\necho 1;"}}],
 "description":"Reviews a piece of code"}
```

## Message templates and content types

`PromptMessage(Role $role, string $messageTemplate, ContentTypes $contentType = TEXT, ?Annotations $annotations = null)`

The template is read differently for each content type:

| `ContentTypes` | Template | How arguments are used |
|----------------|----------|------------------------|
| `TEXT` (default) | Plain text with `{argument}` placeholders | Each `{name}` is replaced with the argument's value. An argument named `meta` becomes the block's `_meta`. |
| `IMAGE` | JSON: `{"data":"<base64>","mimeType":"image/png"}` | The arguments `data`, `mimeType` and `meta`, if given, override the template. |
| `AUDIO` | JSON: `{"data":"<base64>","mimeType":"audio/wav"}` | Same as `IMAGE`. |
| `EMBEDDED_RESOURCE` | JSON: `{"uri":"…","mimeType":"…","text":"…"}` (or `"blob"`) | Merged with the arguments, so an argument can supply `text`, `uri` and so on. |
| `RESOURCE_LINK` | JSON: `{"uri":"…","name":"…"}`, plus optional `title`, `description`, `mimeType`, `size` | Merged with the arguments. **Every** argument must be a `ResourceLink` constructor parameter. |

```php
use Alcedo\Rml\McpServer\Model\Content\ContentTypes;

new PromptMessage(
    Role::User,
    json_encode(['uri' => 'file:///guide.md', 'mimeType' => 'text/markdown']),
    ContentTypes::EMBEDDED_RESOURCE
);
// prompts/get with {"text": "# Guide…"} produces:
// {"role":"user","content":{"type":"resource","resource":{"uri":"file:///guide.md","mimeType":"text/markdown","text":"# Guide…"}}}
```

An `Annotations` object passed to `PromptMessage` is attached to the built content
block. See [Content & models](content-and-models.md#annotations).

## Required arguments

If a required argument is missing, `prompts/get` fails with `-32602 Invalid params`:

```json
{"code":-32602,"message":"Invalid params","data":{
  "prompt":"code_review","arguments":"[]","validation_message":"Argument \"code\" is required."}}
```

Optional arguments that are not supplied stay in the text as the literal `{name}`. Give
them defaults in a [custom prompt](#custom-prompts) if that matters.

## Unknown prompt names

If `get()` returns `null`, or anything else that is not a `Prompt`, the library reports
an unknown prompt as `-32602 Invalid params`, which is what the MCP specification
recommends. It also logs the event at `info`:

```json
{"code":-32602,"message":"Invalid params","data":{"prompt":"nope","validation_message":"Unknown prompt \"nope\"."}}
```

You can also throw a JSON-RPC `ErrorException` from `get()` to choose another code, as the
container above does. Only the **code** reaches the client. The library replaces the
message with the standard text for that code and sets the data to `{"prompt": name}`.

## Errors from `list()`

When `PromptsContainer::list()` throws, the client gets `{"cursor": …}` as the error data,
never your message. An `ErrorException` keeps only its code and is logged at `warning`. A
`ValidationException` gives `-32602 Invalid params` and is logged at `info`. See
[Error handling](error-handling.md).

## Custom prompts

`Prompt` is not final. Override `buildPromptMessages()` to supply defaults, build messages
from live data, or validate arguments:

```php
final class DailyStandupPrompt extends Prompt
{
    public function __construct(private readonly IssueTracker $tracker)
    {
        parent::__construct(
            'standup',
            'Daily stand-up',
            'Summarises yesterday\'s activity',
            [new PromptArgument('team', 'Team', 'Team key')],
        );
    }

    public function buildPromptMessages(array $arguments, ?Annotations $annotations = null): void
    {
        $team = $arguments['team'] ?? 'core';
        $issues = $this->tracker->closedYesterday($team);

        $this->messages = [
            new PromptMessage(Role::User, "Write a stand-up update for {team}:\n{issues}"),
        ];
        parent::buildPromptMessages(['team' => $team, 'issues' => implode("\n", $issues)], $annotations);
    }
}
```

Throw `Exception\MissingPromptArgumentException::forArgument('name')` when a **declared**
argument is missing. The client then gets the same clear "is required" message as above.
Any other `ValidationException` becomes `-32602` without its message, and the exception
is logged.

A prompt also implements `MultiRoundTripRequest` and `RequireMeta`. Before
`buildPromptMessages()` runs, it receives the request's `requestState`, `inputResponses`
and `_meta` (`getRequestState()`, `getInputResponses()`, `getRequestMeta()`).

To ask the client for input before the messages are built, also implement
`Contract\ProvideInputRequests`. See
[A prompt that asks for input](multi-round-trip.md#example-a-prompt-that-asks-for-input).

## `_meta` on prompts

Pass `meta:` to the constructor to attach `_meta` to the prompt. It appears in
`prompts/list` and is merged into the `prompts/get` result. Keys under the reserved
`com.alcedo-rml/` prefix are removed.

```php
new Prompt('code_review', meta: ['com.example/category' => 'engineering'], /* … */);
```
