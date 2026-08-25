<?php

namespace Alcedo\Rml\McpServer;

use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\JsonRpc\ProceduresCollection;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Psr\Container\ContainerInterface;

class McpProceduresCollection extends ProceduresCollection
{
    public function __construct(
        private readonly Server $server,
        private readonly ?ServerProcedure $serverDiscover = null,
        private readonly ?ToolsProcedure $toolsProcedure = null,
        private readonly ?PromptsProcedure $promptsProcedure = null,
        private readonly ?ResourcesProcedure $resourceProcedure = null,
        // private ?CollectionInterface $extensions = null,
        ContainerInterface $provider
    ) {
        parent::__construct($provider, []);

        $this->loadProcedureMap($this->serverDiscover);
        $this->loadProcedureMap($this->toolsProcedure);
        $this->loadProcedureMap($this->promptsProcedure);
        $this->loadProcedureMap($this->resourceProcedure);
    }

    public function loadProcedureMap(McpProcedure $procedure): void
    {
        foreach ($procedure->getProceduresMap($this->server) as $name => $procedure) {
            $this->add($name, $procedure);
        }
    }
}
