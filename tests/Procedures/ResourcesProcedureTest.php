<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use PHPUnit\Framework\TestCase;

class ResourcesProcedureTest extends TestCase
{
    public function testGetProceduresMapReturnsNoProcedures(): void
    {
        $server = new Server('test-server', '1.0.0');

        $this->assertSame([], new ResourcesProcedure()->getProceduresMap($server));
    }
}
