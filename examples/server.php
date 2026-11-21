<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Attribute\McpTool;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Model\Server as ServerModel;
use Alcedo\Rml\McpServer\Notification\InMemoryNotificationEmitter;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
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
use Alcedo\Rml\McpServer\Result\Tool\ToolAnnotations;
use Alcedo\Rml\McpServer\Role;
use Psr\Container\ContainerInterface;

class ServerRepository implements ServerRepositoryInterface
{
    public function findByName(string $name, string $version = '1.0.0'): ServerModel
    {
        return new ServerModel(
            $name,
            $version,
            'This is an example of MCP server using the STDIO',
            3600000,
            'public'
        );
    }

    public function getDefault(): ServerModel
    {
        return $this->findByName('default');
    }
}

class ToolsContainer implements ToolRepositoryInterface
{
    public function list(string $cursor): array
    {
        $tool = $this->get('test_tool');

        return [$tool];
    }

    public function has(string $id): bool
    {
        return $id === 'test_tool';
    }

    public function get(string $id): ?McpTool
    {
        return new McpTool(
            name: $id,
            title: 'Test Tool',
            description: 'This is a tool for testing purposes',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'location' => [
                        'type' => 'string',
                        'description' => 'City name or zip code',
                    ],
                ],
                'required' => ['location'],
            ],
            annotations: new ToolAnnotations('Test Tool'),
            icons: [
                new Icon(
                    'https://images.icon-icons.com/2611/PNG/96/videoconference_remote_work_communication_meeting_online_icon_156845.png',
                    'image/png',
                    ['96x96']
                )
            ]
        );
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

class ResourcesContainer implements ResourcesContainerInterface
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
            throw new ValidationException('Unknown resource uri');
        }

        return [new TextResourceContents($uri, $this->contents[$uri], $resource->mimeType)];
    }

    public function listTemplates(string $cursor = ''): array
    {
        return $this->templates;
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

$serverProcedure = new ServerProcedure();
$toolsProcedure = new ToolsProcedure(new ToolsContainer);
$promptsProcedure = new PromptsProcedure(new PromptsContainer);
$resourcesProcedure = new ResourcesProcedure(new ResourcesContainer);
$subscriptionsProcedure = new SubscriptionsProcedure(new InMemoryNotificationEmitter());

$container = new class (
    $serverProcedure,
    $toolsProcedure,
    $promptsProcedure,
    $resourcesProcedure,
    $subscriptionsProcedure
) implements ContainerInterface
{
    private array $procedures;

    public function __construct(
        ServerProcedure $serverProcedure,
        ToolsProcedure $toolsProcedure,
        PromptsProcedure $promptsProcedure,
        ResourcesProcedure $resourcesProcedure,
        SubscriptionsProcedure $subscriptionsProcedure
    ) {
        $this->procedures = [
            ServerProcedure::class => $serverProcedure,
            ToolsProcedure::class => $toolsProcedure,
            PromptsProcedure::class => $promptsProcedure,
            ResourcesProcedure::class => $resourcesProcedure,
            SubscriptionsProcedure::class => $subscriptionsProcedure,
        ];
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
    $subscriptionsProcedure
);

$rpcServer = new Alcedo\Rml\McpServer\McpServer($mpcProceduresCollection, new RequestFactory());
