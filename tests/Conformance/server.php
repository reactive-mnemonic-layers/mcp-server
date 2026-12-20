<?php

/**
 * The HTTP server that the MCP conformance suite tests, see run.sh. The names of the tools, prompts
 * and resources, and what they return, are defined by the scenarios of the suite.
 *
 * Router script of PHP's built-in web server: every request builds the server again.
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/../../vendor/autoload.php';

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest;
use Alcedo\Rml\McpServer\Contract\ProvideInputRequests;
use Alcedo\Rml\McpServer\Contract\RequireMeta;
use Alcedo\Rml\McpServer\Contract\RequireProgress;
use Alcedo\Rml\McpServer\Exception\ResourceNotFoundException;
use Alcedo\Rml\McpServer\Exception\ToolExecutionException;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\ClientCapabilities;
use Alcedo\Rml\McpServer\Model\Content\AudioContent;
use Alcedo\Rml\McpServer\Model\Content\ContentTypes;
use Alcedo\Rml\McpServer\Model\Content\EmbeddedResource;
use Alcedo\Rml\McpServer\Model\Content\ImageContent;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
use Alcedo\Rml\McpServer\Model\ElicitRequest;
use Alcedo\Rml\McpServer\Model\MultiRoundTripRequestTrait;
use Alcedo\Rml\McpServer\Model\ProgressAwareTrait;
use Alcedo\Rml\McpServer\Model\PromptReference;
use Alcedo\Rml\McpServer\Model\RequestMetaAwareTrait;
use Alcedo\Rml\McpServer\Model\Resource\BlobResourceContents;
use Alcedo\Rml\McpServer\Model\Resource\TextResourceContents;
use Alcedo\Rml\McpServer\Model\ResourceTemplateReference;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\CompletionProcedure;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\CompletionProvider;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Alcedo\Rml\McpServer\Result\InputRequestsResult;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use Alcedo\Rml\McpServer\Result\Prompt\PromptArgument;
use Alcedo\Rml\McpServer\Result\Prompt\PromptMessage;
use Alcedo\Rml\McpServer\Result\Resource\Resource;
use Alcedo\Rml\McpServer\Result\Resource\ResourceTemplate;
use Alcedo\Rml\McpServer\Result\Tool\Tool as ToolResult;
use Alcedo\Rml\McpServer\Role;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use Psr\Container\ContainerInterface;

const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';
const WAV = 'UklGRiQAAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YQAAAAA=';

/**
 * A form with one field.
 */
function form(string $message, string $field, string $type = 'string'): array
{
    return ElicitRequest::form($message, [
        'type' => 'object',
        'properties' => [$field => ['type' => $type]],
        'required' => [$field],
    ])->jsonSerialize();
}

function sampling(string $question, int $maxTokens): array
{
    return ['method' => 'sampling/createMessage', 'params' => [
        'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $question]]],
        'maxTokens' => $maxTokens,
    ]];
}

/**
 * Signs a request state, because the client can change it.
 */
function signState(string $state): string
{
    return $state . '.' . hash_hmac('sha256', $state, 'only-for-tests');
}

/**
 * @throws ErrorException If the client changed the state.
 */
function verifyState(string $signed): string
{
    $state = explode('.', $signed)[0];
    if (!hash_equals(signState($state), $signed)) {
        throw new ErrorException('Invalid request state', ErrorCodes::INVALID_PARAMS->value);
    }

    return $state;
}

/**
 * A tool whose closure gets the arguments and the tool, to read the answers and the state from.
 */
final class ConformanceTool implements MultiRoundTripRequest, RequireMeta, RequireProgress
{
    use MultiRoundTripRequestTrait {
        setRequestState as private keepRequestState;
    }
    use RequestMetaAwareTrait;
    use ProgressAwareTrait {
        reportProgress as public;
    }

    public function __construct(private readonly Closure $run)
    {
    }

    /**
     * Verifies the state here, before the tool runs: an error in the tool itself would be sent as
     * a result with `isError`, but MCP requires a JSON-RPC error for a state that was changed.
     */
    public function setRequestState(string $requestState): void
    {
        $this->keepRequestState($requestState === '' ? '' : verifyState($requestState));
    }

    public function __invoke(mixed ...$arguments): mixed
    {
        return ($this->run)($arguments, $this);
    }

    /**
     * @return mixed A field the user entered in a form, or null without a valid answer.
     */
    public function field(string $key, string $field): mixed
    {
        $answer = $this->getInputResponses()[$key] ?? null;

        return is_array($answer) && ($answer['action'] ?? null) === 'accept' ? $answer['content'][$field] ?? null : null;
    }
}

final class ContextPrompt extends Prompt implements ProvideInputRequests
{
    public function getInputRequests(array $arguments): ?InputRequestsResult
    {
        return $this->context() !== null
            ? null
            : new InputRequestsResult(['user_context' => form('What context should the prompt use?', 'context')], '');
    }

    public function buildPromptMessages(array $arguments, ?Annotations $annotations = null): void
    {
        parent::buildPromptMessages(['context' => $this->context()] + $arguments, $annotations);
    }

    private function context(): ?string
    {
        return $this->getInputResponses()['user_context']['content']['context'] ?? null;
    }
}

$askName = static function (array $arguments, ConformanceTool $tool): InputRequestsResult|string {
    $name = $tool->field('user_name', 'name');

    return is_string($name)
        ? "Hello, $name!"
        : new InputRequestsResult(['user_name' => form('What is your name?', 'name')], '');
};

$tools = [
    'test_simple_text' => static fn (): string => 'This is a simple text response for testing.',
    'test_image_content' => static fn (): ImageContent => new ImageContent(PNG, 'image/png'),
    'test_audio_content' => static fn (): AudioContent => new AudioContent(WAV, 'audio/wav'),
    'test_embedded_resource' => static fn (): EmbeddedResource => new EmbeddedResource(
        new TextResourceContents('test://embedded-resource', 'This is an embedded resource content.', 'text/plain')
    ),
    'test_multiple_content_types' => static fn (): ToolResult => new ToolResult('complete', [
        new TextContent('Multiple content types test:'),
        new ImageContent(PNG, 'image/png'),
        new EmbeddedResource(new TextResourceContents(
            'test://mixed-content-resource',
            '{"test":"data","value":123}',
            'application/json'
        )),
    ]),
    'test_error_handling' => static fn () => throw new ToolExecutionException(
        'This tool intentionally returns an error for testing'
    ),
    'test_logging_tool' => static fn (): string => 'Nothing was logged.',
    'test_tool_with_progress' => static function (array $arguments, ConformanceTool $tool): string {
        foreach ([0, 50, 100] as $progress) {
            $tool->reportProgress($progress, 100, "Completed step $progress of 100");
            usleep(50_000);
        }

        return 'Done.';
    },
    'test_custom_header' => static fn (array $arguments): string => 'Region: ' . $arguments['region'],
    'json_schema_2020_12_tool' => static fn (): string => 'ok',
    'test_missing_capability' => static fn (): InputRequestsResult => new InputRequestsResult(
        ['question' => sampling('Anything?', 10)],
        ''
    ),
    'test_streaming_elicitation' => $askName,
    'test_input_required_result_elicitation' => $askName,
    'test_input_required_result_sampling' => static fn (array $arguments, ConformanceTool $tool): InputRequestsResult|string =>
        $tool->getInputResponses()['capital_question']['content']['text']
            ?? new InputRequestsResult(['capital_question' => sampling('What is the capital of France?', 100)], ''),
    'test_input_required_result_list_roots' => static function (array $arguments, ConformanceTool $tool): InputRequestsResult|string {
        $roots = $tool->getInputResponses()['client_roots']['roots'] ?? null;

        return $roots === null
            ? new InputRequestsResult(['client_roots' => ['method' => 'roots/list', 'params' => (object) []]], '')
            : 'Roots: ' . implode(', ', array_column($roots, 'uri'));
    },
    'test_input_required_result_request_state' => static function (array $arguments, ConformanceTool $tool): InputRequestsResult|string {
        if ($tool->field('confirm', 'ok') === null) {
            return new InputRequestsResult(['confirm' => form('Please confirm', 'ok', 'boolean')], signState('confirm'));
        }

        return $tool->getRequestState() === 'confirm' ? 'state-ok' : 'unknown state';
    },
    'test_input_required_result_tampered_state' => static function (array $arguments, ConformanceTool $tool): InputRequestsResult|string {
        if ($tool->getRequestState() === '') {
            return new InputRequestsResult(['confirm' => form('Please confirm', 'ok', 'boolean')], signState('confirm'));
        }

        return 'state-ok';
    },
    'test_input_required_result_multiple_inputs' => static function (array $arguments, ConformanceTool $tool): InputRequestsResult|string {
        $inputRequests = [
            'user_name' => form('What is your name?', 'name'),
            'greeting' => sampling('Generate a greeting', 50),
            'client_roots' => ['method' => 'roots/list', 'params' => (object) []],
        ];
        if (array_diff_key($inputRequests, $tool->getInputResponses()) !== []) {
            return new InputRequestsResult($inputRequests, signState('multiple'));
        }

        return 'All answers received.';
    },
    'test_input_required_result_multi_round' => static function (array $arguments, ConformanceTool $tool): InputRequestsResult|string {
        $state = $tool->getRequestState();
        if ($state === 'round-2' && $tool->field('step2', 'color') !== null) {
            return 'Both steps are complete.';
        }

        return $state === 'round-2' || ($state === 'round-1' && $tool->field('step1', 'name') !== null)
            ? new InputRequestsResult(['step2' => form('Step 2: What is your favorite color?', 'color')], signState('round-2'))
            : new InputRequestsResult(['step1' => form('Step 1: What is your name?', 'name')], signState('round-1'));
    },
    'test_input_required_result_capabilities' => static function (array $arguments, ConformanceTool $tool): InputRequestsResult|string {
        $client = ClientCapabilities::fromMeta($tool->getRequestMeta());
        $inputRequests = array_filter([
            'user_name' => $client->supports('elicitation', 'form') ? form('What is your name?', 'name') : null,
            'greeting' => $client->supports('sampling') ? sampling('Generate a greeting', 50) : null,
        ]);

        return $inputRequests === [] ? 'The client cannot give any input.' : new InputRequestsResult($inputRequests, '');
    },
];

$inputSchemas = [
    'test_custom_header' => [
        'type' => 'object',
        'properties' => ['region' => ['type' => 'string', 'x-mcp-header' => 'Region']],
        'required' => ['region'],
    ],
    'json_schema_2020_12_tool' => [
        '$schema' => 'https://json-schema.org/draft/2020-12/schema',
        'type' => 'object',
        '$defs' => ['address' => [
            '$anchor' => 'addressDef',
            'type' => 'object',
            'properties' => ['street' => ['type' => 'string'], 'city' => ['type' => 'string']],
        ]],
        'properties' => [
            'name' => ['type' => 'string'],
            'address' => ['$ref' => '#/$defs/address'],
            'contactMethod' => ['type' => 'string', 'enum' => ['phone', 'email']],
            'phone' => ['type' => 'string'],
            'email' => ['type' => 'string'],
        ],
        'allOf' => [['anyOf' => [['required' => ['phone']], ['required' => ['email']]]]],
        'if' => ['properties' => ['contactMethod' => ['const' => 'phone']], 'required' => ['contactMethod']],
        'then' => ['required' => ['phone']],
        'else' => ['required' => ['email']],
        'additionalProperties' => false,
    ],
];

$toolsContainer = new class ($tools, $inputSchemas) implements ToolsContainer {
    public function __construct(private readonly array $tools, private readonly array $inputSchemas)
    {
    }

    public function list(string $cursor): array
    {
        return array_map(fn (string $name): array => [
            'name' => $name,
            'description' => "The tool $name of the conformance suite",
            'inputSchema' => $this->inputSchemas[$name] ?? ['type' => 'object'],
        ], array_keys($this->tools));
    }

    public function has(string $id): bool
    {
        return isset($this->tools[$id]);
    }

    public function get(string $id): ?ConformanceTool
    {
        return $this->has($id) ? new ConformanceTool($this->tools[$id]) : null;
    }
};

$prompts = [
    new Prompt('test_simple_prompt', description: 'A prompt without arguments', messages: [
        new PromptMessage(Role::User, 'This is a simple prompt for testing.'),
    ]),
    new Prompt('test_prompt_with_arguments', description: 'A prompt with arguments', arguments: [
        new PromptArgument('arg1', description: 'First test argument', required: true),
        new PromptArgument('arg2', description: 'Second test argument', required: true),
    ], messages: [
        new PromptMessage(Role::User, "Prompt with arguments: arg1='{arg1}', arg2='{arg2}'"),
    ]),
    new class (
        'test_prompt_with_embedded_resource',
        description: 'A prompt with a resource',
        arguments: [new PromptArgument('resourceUri', description: 'URI of the resource to embed', required: true)],
        messages: [
            new PromptMessage(
                Role::User,
                '{"mimeType":"text/plain","text":"Embedded resource content for testing."}',
                ContentTypes::EMBEDDED_RESOURCE
            ),
            new PromptMessage(Role::User, 'Please process the embedded resource above.'),
        ]
    ) extends Prompt {
        public function buildPromptMessages(array $arguments, ?Annotations $annotations = null): void
        {
            parent::buildPromptMessages($arguments + ['uri' => $arguments['resourceUri'] ?? ''], $annotations);
        }
    },
    new Prompt('test_prompt_with_image', description: 'A prompt with an image', messages: [
        new PromptMessage(Role::User, json_encode(['data' => PNG, 'mimeType' => 'image/png']), ContentTypes::IMAGE),
        new PromptMessage(Role::User, 'Please analyze the image above.'),
    ]),
    new ContextPrompt('test_input_required_result_prompt', description: 'A prompt that asks for input', messages: [
        new PromptMessage(Role::User, 'Use this context: {context}'),
    ]),
];

$promptsContainer = new class ($prompts) implements PromptsContainer {
    public function __construct(private readonly array $prompts)
    {
    }

    public function list(string $cursor = ''): array
    {
        return $this->prompts;
    }

    public function has(string $id): bool
    {
        return $this->get($id) !== null;
    }

    public function get(string $id): ?Prompt
    {
        return array_find($this->prompts, static fn (Prompt $prompt): bool => $prompt->name === $id);
    }
};

$resourcesContainer = new class () implements ResourcesContainer {
    public function list(string $cursor = ''): array
    {
        return [
            new Resource('test://static-text', 'static-text', description: 'A text', mimeType: 'text/plain'),
            new Resource('test://static-binary', 'static-binary', description: 'An image', mimeType: 'image/png'),
        ];
    }

    public function listTemplates(string $cursor = ''): array
    {
        return [new ResourceTemplate(
            'test://template/{id}/data',
            'template',
            description: 'Data of an id',
            mimeType: 'application/json'
        )];
    }

    public function read(string $uri): array
    {
        if (preg_match('#^test://template/([^/]+)/data$#D', $uri, $matches) === 1) {
            $data = ['id' => $matches[1], 'templateTest' => true, 'data' => "Data for ID: $matches[1]"];

            return [new TextResourceContents($uri, json_encode($data), 'application/json')];
        }

        return match ($uri) {
            'test://static-text' => [
                new TextResourceContents($uri, 'This is the content of the static text resource.', 'text/plain'),
            ],
            'test://static-binary' => [new BlobResourceContents($uri, PNG, 'image/png')],
            default => throw new ResourceNotFoundException($uri),
        };
    }
};

$completions = new class () implements CompletionProvider {
    public function complete(
        PromptReference|ResourceTemplateReference $ref,
        string $argumentName,
        string $argumentValue,
        array $contextArguments = []
    ): array {
        return ['values' => array_values(array_filter(
            ['paris', 'park', 'party'],
            static fn (string $value): bool => str_starts_with($value, $argumentValue)
        ))];
    }
};

$procedures = [
    ServerProcedure::class => new ServerProcedure(),
    ToolsProcedure::class => new ToolsProcedure($toolsContainer),
    PromptsProcedure::class => new PromptsProcedure($promptsContainer),
    ResourcesProcedure::class => new ResourcesProcedure($resourcesContainer),
    CompletionProcedure::class => new CompletionProcedure($completions),
];
$container = new class ($procedures) implements ContainerInterface {
    public function __construct(private readonly array $procedures)
    {
    }

    public function get(string $id): object
    {
        return $this->procedures[$id];
    }

    public function has(string $id): bool
    {
        return isset($this->procedures[$id]);
    }
};

$transport = new HttpTransport(
    new Request($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], getallheaders(), file_get_contents('php://input')),
    new Response(headers: ['Content-Type' => 'application/json'])
);
(new McpServer(new McpProtocol(
    $procedures[ServerProcedure::class],
    $procedures[ToolsProcedure::class],
    $procedures[PromptsProcedure::class],
    $procedures[ResourcesProcedure::class],
    $container,
    completionProcedure: $procedures[CompletionProcedure::class]
), new RequestFactory()))->withTransport($transport)->handle(new Server('conformance', '1.0.0'));

$response = $transport->getOutput();
http_response_code($response->getStatusCode());
foreach ($response->getHeaders() as $name => $values) {
    header($name . ': ' . implode(', ', $values));
}
$body = $response->getBody();
if ($body->isSeekable()) {
    $body->rewind();
}
while (!$body->eof()) {
    echo $body->read(8192);
    flush();
}
