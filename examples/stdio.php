<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\DTO\Error;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\JsonRpc\Server;
use Alcedo\Rml\McpServer\Model\Server as ServerModel;
use Alcedo\Rml\McpServer\Procedures\ServerDiscover;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use Alcedo\Rml\McpServer\Repository\ServerRepository as ServerRepositoryInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

class ServerRepository implements ServerRepositoryInterface
{
    public function findByName(string $name, string $version = '1.0.0'): ServerModel
    {
        return new ServerModel(
            $name,
            $version,
            ['2026-07-28'],
            [
                'lifecycles' => [],
                'tools' => [],
                'resources' => [],
                'prompts' => [],
                'samplings' => [],
                'elicitations' => [],
                'roots' => [],
                'completions' => [],
                'loggings' => [],
            ],
            'This is an example of MCP server using the STDIO',
            3600000,
            'public'
        );
    }
}

$server = new Server(new RequestFactory(), new class implements ContainerInterface
{
    private array $procedures = [
        'server/discover' => ServerDiscover::class
    ];

    public function get(string $id)
    {
        if ($this->has($id)) {
            switch ($id) {
                case 'server/discover':
                    return new ServerDiscover(new ServerRepository());
            };

        }

        throw new InvalidArgumentException('Unknown procedure');
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->procedures);
    }
});
$transport = new StdioTransport(STDIN, STDOUT, new NullLogger());

try {
    $request = $transport->readInput();
    $response = $server->execute($request);
    if ($response->isError()) {
        $error = $response->error();
        $code = $error->code();
        if ($code >= ErrorCodes::SERVER_ERROR_START && $code <= ErrorCodes::SERVER_ERROR_END) {
            // MCP specific error...
        }
    }
    $transport->writeOutput($response);
} catch (\Throwable $exception) {
    $transport->writeOutput(new Response(error: new Error($exception->getCode(), $exception->getMessage())));
}
