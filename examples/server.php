<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Contract\ProvideCacheHints;
use Alcedo\Rml\McpServer\Exception\ResourceNotFoundException;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Model\PromptReference;
use Alcedo\Rml\McpServer\Model\ResourceTemplateReference;
use Alcedo\Rml\McpServer\Model\Server as ServerModel;
use Alcedo\Rml\McpServer\Notification\InMemoryNotificationEmitter;
use Alcedo\Rml\McpServer\Procedures\CompletionProcedure;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\CompletionProvider as CompletionProviderInterface;
use Alcedo\Rml\McpServer\Repository\PromptsContainer as PromptsContainerInterface;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer as ResourcesContainerInterface;
use Alcedo\Rml\McpServer\Repository\ServerRepository as ServerRepositoryInterface;
use Alcedo\Rml\McpServer\Repository\ToolsContainer as ToolRepositoryInterface;
use Alcedo\Rml\McpServer\Model\Resource\TextResourceContents;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use Alcedo\Rml\McpServer\Result\Prompt\PromptArgument;
use Alcedo\Rml\McpServer\Result\Prompt\PromptMessage;
use Alcedo\Rml\McpServer\Result\Resource\Resource;
use Alcedo\Rml\McpServer\Result\Resource\ResourceTemplate;
use Alcedo\Rml\McpServer\Utility\Cache;
use Alcedo\Rml\McpServer\Result\Tool\ToolAnnotations;
use Alcedo\Rml\McpServer\Role;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;

class ServerRepository implements ServerRepositoryInterface
{
    public function findByName(string $name, string $version = '1.0.0'): ServerModel
    {
        return new ServerModel(
            $name,
            $version,
            'This is an example of MCP server',
            3600000,
            'public',

        );
    }

    public function getDefault(): ServerModel
    {
        return $this->findByName('default');
    }
}

class ToolsContainer implements ToolRepositoryInterface
{
    private const string TEST_TOOL_NAME = 'test_tool';

    public function list(string $cursor): array
    {
        return [
            [
                'name' => self::TEST_TOOL_NAME,
                'title' => 'Test Tool',
                'description' => 'This is a tool for testing purposes',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'location' => [
                            'type' => 'string',
                            'description' => 'City name or zip code',
                        ],
                    ],
                    'required' => ['location'],
                ],
                'annotations' => new ToolAnnotations('Test Tool'),
                'icons' => [
                    new Icon(
                        'https://images.icon-icons.com/2611/PNG/96/videoconference_remote_work_communication_meeting_online_icon_156845.png',
                        'image/png',
                        ['96x96']
                    )
                ]
            ]
        ];
    }

    public function has(string $id): bool
    {
        return $id === self::TEST_TOOL_NAME;
    }

    public function get(string $id): ?callable
    {
        if ($this->has($id)) {
            return fn(string $location) => self::TEST_TOOL_NAME . ' :: ' . $location;
        }

        return null;
    }
}

class PromptsContainer implements PromptsContainerInterface
{
    private array $prompts;

    public function __construct()
    {
        $this->prompts = [
            new Prompt(
                'summarize',
                'Summarize',
                'Summarizes a piece of text',
                [
                    new PromptArgument('text', 'Text', 'The text to summarize', true),
                ],
                messages: [
                    new PromptMessage(Role::User, 'Summarize the following text: {text}'),
                ]
            ),
        ];
    }

    public function list(string $cursor = ''): array
    {
        return $this->prompts;
    }

    public function has(string $id): bool
    {
        foreach ($this->prompts as $prompt) {
            if ($prompt->name === $id) {
                return true;
            }
        }

        return false;
    }

    public function get(string $id): ?Prompt
    {
        foreach ($this->prompts as $prompt) {
            if ($prompt->name === $id) {
                return $prompt;
            }
        }

        return null;
    }
}

class ResourcesContainer implements ResourcesContainerInterface, ProvideCacheHints
{
    private array $resources;

    private array $contents;

    private array $templates;

    public function __construct()
    {
        $this->resources = [
            new Resource(
                'file:///example.txt',
                'example',
                'Example Resource',
                'This is a resource for testing purposes',
                'text/plain'
            ),
        ];

        $this->contents = [
            'file:///example.txt' => 'This is the content of the example resource.',
        ];

        $this->templates = [
            new ResourceTemplate(
                'file:///{name}.txt',
                'example-template',
                'Example Resource Template',
                'Resolves to a text file identified by its name',
                'text/plain'
            ),
        ];
    }

    public function list(string $cursor = ''): array
    {
        return $this->resources;
    }

    public function read(string $uri): array
    {
        $resource = $this->get($uri);
        if (!$resource || !array_key_exists($uri, $this->contents)) {
            throw new ResourceNotFoundException($uri);
        }

        return [new TextResourceContents($uri, $this->contents[$uri], $resource->mimeType)];
    }

    public function listTemplates(string $cursor = ''): array
    {
        return $this->templates;
    }

    public function getCacheHints(string $method, array $params): ?Cache
    {
        // The example contents are static and the same for every caller, so clients and
        // shared caches may keep a read for a minute. Use "private" for content that
        // depends on the caller. Returning null keeps the defaults (0, "public"), as for
        // the lists here.
        return $method === 'resources/read' ? new Cache(60_000, 'public') : null;
    }

    public function has(string $id): bool
    {
        foreach ($this->resources as $resource) {
            if ($resource->uri === $id) {
                return true;
            }
        }

        return false;
    }

    public function get(string $id): ?Resource
    {
        foreach ($this->resources as $resource) {
            if ($resource->uri === $id) {
                return $resource;
            }
        }

        return null;
    }
}

class CompletionsContainer implements CompletionProviderInterface
{
    public function complete(
        PromptReference|ResourceTemplateReference $ref,
        string $argumentName,
        string $argumentValue,
        array $contextArguments = []
    ): array {
        $candidates = match (true) {
            $ref instanceof PromptReference && $ref->name === 'summarize' && $argumentName === 'text' => [
                'This is the content of the example resource.',
            ],
            $ref instanceof ResourceTemplateReference => ['example'],
            default => [],
        };

        $values = array_values(array_filter(
            $candidates,
            static fn (string $candidate): bool => str_starts_with($candidate, $argumentValue)
        ));

        return ['values' => $values, 'total' => count($values), 'hasMore' => false];
    }
}

// Writes to stderr, because stdout carries the protocol in a stdio server. It is opened by its
// name: PHP defines the constant STDERR on the command line only, not under a web server.
$logger = new class extends AbstractLogger
{
    /** @var resource */
    private $outputStream;

    public function __construct()
    {
        $this->outputStream = fopen('php://stderr', 'w');
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $line = sprintf('[%s] %s :: %s', new DateTime()->format('Y-m-d H:i:s.u'), $level, $message);
        if ($context !== []) {
            // json_encode() only sees public properties, so it would make an exception "{}".
            $context = array_map(
                static fn (mixed $value): mixed => $value instanceof \Throwable ? (string) $value : $value,
                $context
            );
            $line .= ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        fwrite($this->outputStream, $line . PHP_EOL);
    }
};

$serverProcedure = new ServerProcedure();
$toolsProcedure = new ToolsProcedure(new ToolsContainer, logger: $logger);
$promptsProcedure = new PromptsProcedure(new PromptsContainer, $logger);
$resourcesProcedure = new ResourcesProcedure(new ResourcesContainer, $logger);
$completionProcedure = new CompletionProcedure(new CompletionsContainer, $logger);
// Only for stdio. Over HTTP, every open subscription occupies a PHP worker, and the web server
// built into PHP has one: the first subscription would block all other requests. An emitter in
// memory would not get notifications from other requests either. See docs/subscriptions.md.
$subscriptionsProcedure = PHP_SAPI === 'cli'
    ? new SubscriptionsProcedure(new InMemoryNotificationEmitter(), logger: $logger)
    : null;

$container = new class (
    $serverProcedure,
    $toolsProcedure,
    $promptsProcedure,
    $resourcesProcedure,
    $subscriptionsProcedure,
    $completionProcedure
) implements ContainerInterface
{
    private array $procedures;

    public function __construct(
        ServerProcedure $serverProcedure,
        ToolsProcedure $toolsProcedure,
        PromptsProcedure $promptsProcedure,
        ResourcesProcedure $resourcesProcedure,
        ?SubscriptionsProcedure $subscriptionsProcedure,
        CompletionProcedure $completionProcedure
    ) {
        $this->procedures = array_filter([
            ServerProcedure::class => $serverProcedure,
            ToolsProcedure::class => $toolsProcedure,
            PromptsProcedure::class => $promptsProcedure,
            ResourcesProcedure::class => $resourcesProcedure,
            SubscriptionsProcedure::class => $subscriptionsProcedure,
            CompletionProcedure::class => $completionProcedure,
        ]);
    }

    public function get(string $id)
    {
        if ($this->has($id)) {
            return $this->procedures[$id];
        }

        throw new InvalidArgumentException('Unknown procedure');
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->procedures);
    }
};

$mpcProceduresCollection = new McpProtocol(
    $serverProcedure,
    $toolsProcedure,
    $promptsProcedure,
    $resourcesProcedure,
    $container,
    $subscriptionsProcedure,
    $completionProcedure
);

$rpcServer = new Alcedo\Rml\McpServer\McpServer($mpcProceduresCollection, new RequestFactory());
