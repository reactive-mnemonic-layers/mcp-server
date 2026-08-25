<?php

namespace Alcedo\Rml\McpServer;

use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\JsonRpc\ProceduresCollection;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Psr\Container\ContainerInterface;

final class McpProceduresCollection extends ProceduresCollection implements ServerAware
{
    use ServerAwareTrait;

    public function __construct(
        private readonly ?ServerProcedure $serverProcedure,
        private readonly ?ToolsProcedure $toolsProcedure,
        private readonly ?PromptsProcedure $promptsProcedure,
        private readonly ?ResourcesProcedure $resourceProcedure,
        ContainerInterface $provider
    ) {
        parent::__construct($provider, []);
    }

    public function init(Server $server): void
    {
        try {
            $this->assertServerIsSame($server);
        } catch (\InvalidArgumentException) {
            $this->setServer($server);
            $this->loadProcedureMap($this->serverProcedure);
            $this->loadProcedureMap($this->toolsProcedure);
            $this->loadProcedureMap($this->promptsProcedure);
            $this->loadProcedureMap($this->resourceProcedure);
        }
    }

    private function loadProcedureMap(McpProcedure $procedure): void
    {
        if (!$this->getServer()) {
            throw new \RuntimeException('Server not found');
        }

        if ($procedure instanceof ServerAware) {
            $procedure->setServer($this->server);
        }

        foreach ($procedure->getProceduresMap($this->getServer()) as $name => $procedure) {
            $this->add($name, $procedure);
        }
    }
}
