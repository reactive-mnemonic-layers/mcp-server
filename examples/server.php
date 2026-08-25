<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\JsonRpc\Server as RpcServer;
use Alcedo\Rml\McpServer\McpProceduresCollection;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Model\Server as ServerModel;
use Alcedo\Rml\McpServer\Model\Tool\ListToolsResult;
use Alcedo\Rml\McpServer\Model\Tool\Tool as ToolModel;
use Alcedo\Rml\McpServer\Model\Tool\ToolAnnotations;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\ServerRepository as ServerRepositoryInterface;
use Alcedo\Rml\McpServer\Repository\ToolRepository as ToolRepositoryInterface;
use Psr\Container\ContainerInterface;

class ServerRepository implements ServerRepositoryInterface
{
    public function findByName(string $name, string $version = '1.0.0'): ServerModel
    {
        return new ServerModel(
            $name,
            $version,
            ['2026-07-28'],
            [
                'tools' => [
                    'listChanged' => true,
                ],
            ],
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

class ToolRepository implements ToolRepositoryInterface
{
    public function findList(string $cursor): ListToolsResult
    {
        $tool = $this->findByName('test_tool');

        return new ListToolsResult(
            [$tool],
            base64_encode($cursor),
            3600000,
            'public'
        );
    }

    public function findByName(string $name): ?ToolModel
    {
        return new ToolModel(
            $name,
            'Test Tool',
            'This is a tool for testing purposes',
            [
                'type' => 'object',
                'properties' => [
                    'location' => [
                        'type' => 'string',
                        'description' => 'City name or zip code',
                    ],
                ],
                'required' => ['location'],
            ],
            null,
            new ToolAnnotations('Test Tool'),
            [
                new Icon(
                    'https://images.icon-icons.com/2611/PNG/96/videoconference_remote_work_communication_meeting_online_icon_156845.png',
                    'image/png',
                    ['96x96']
                )
            ]
        );
    }
}

$container = new class implements ContainerInterface
{
    private array $procedures = [];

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

$mpcProceduresCollection = new McpProceduresCollection(
    new ServerProcedure(),
    new ToolsProcedure(new ToolRepository),
    new PromptsProcedure(),
    new ResourcesProcedure(),
    $container
);

$rpcServer = new Alcedo\Rml\McpServer\McpServer($mpcProceduresCollection, new RequestFactory());
