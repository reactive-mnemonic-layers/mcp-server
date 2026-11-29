# Completions

`completion/complete` gives autocompletion suggestions for a **prompt argument** or a
**resource-template variable** while the user types. Clients use it to show
suggestions in pickers and slash-command menus.

You provide completions by implementing `Repository\CompletionProvider` and passing it to
`Procedures\CompletionProcedure`. When the procedure is configured, the server advertises
the `completions` capability.

## The `CompletionProvider` interface

```php
namespace Alcedo\Rml\McpServer\Repository;

interface CompletionProvider
{
    /**
     * @return array{values: string[], total?: int, hasMore?: bool}
     */
    public function complete(
        PromptReference|ResourceTemplateReference $ref,
        string $argumentName,
        string $argumentValue,
        array $contextArguments = []
    ): array;
}
```

| Parameter | Meaning |
|-----------|---------|
| `$ref` | A `Model\PromptReference` (`->name`, `->title`) or a `Model\ResourceTemplateReference` (`->uri`) |
| `$argumentName` | The argument being completed |
| `$argumentValue` | What the user has typed so far |
| `$contextArguments` | Arguments already filled in (`context.arguments` in the request) |

## Example

```php
use Alcedo\Rml\McpServer\Model\PromptReference;
use Alcedo\Rml\McpServer\Model\ResourceTemplateReference;
use Alcedo\Rml\McpServer\Repository\CompletionProvider;

final class Completions implements CompletionProvider
{
    private const LANGUAGES = ['go', 'java', 'javascript', 'php', 'python', 'rust'];

    public function complete(
        PromptReference|ResourceTemplateReference $ref,
        string $argumentName,
        string $argumentValue,
        array $contextArguments = []
    ): array {
        $candidates = match (true) {
            $ref instanceof PromptReference && $ref->name === 'code_review' && $argumentName === 'language'
                => self::LANGUAGES,
            $ref instanceof ResourceTemplateReference && $ref->uri === 'file:///{path}'
                => glob('/srv/docs/*.md') ?: [],
            default => [],
        };

        $values = array_values(array_filter(
            $candidates,
            fn (string $c): bool => str_starts_with($c, $argumentValue)
        ));

        return ['values' => $values, 'total' => count($values), 'hasMore' => false];
    }
}
```

Request:

```json
{"jsonrpc":"2.0","id":7,"method":"completion/complete","params":{
  "ref":{"type":"ref/prompt","name":"code_review"},
  "argument":{"name":"language","value":"ja"},
  "context":{"arguments":{"code":"..."}},
  "_meta":{ ... }}}
```

Response:

```json
{"jsonrpc":"2.0","id":7,"result":{"resultType":"complete",
  "completion":{"values":["java","javascript"],"total":2,"hasMore":false}}}
```

## Rules

- `ref.type` must be `ref/prompt` (with a valid `name`) or `ref/resource` (with a
  non-empty `uri`). Any other value returns `-32602 Invalid params` with a
  `validation_message`.
- At most **100** values are returned. If the provider returns more, the list is cut to
  100 and `hasMore` is set to `true`.
- `total` and `hasMore` are optional. They are left out of the result when the provider
  does not return them.
- Errors from the provider follow the [usual rules](error-handling.md): an `ErrorException`
  keeps its code, and a `ValidationException` becomes `-32602` without its message.
