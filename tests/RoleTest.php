<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\McpServer\Role;
use PHPUnit\Framework\TestCase;

class RoleTest extends TestCase
{
    public function testCaseValues(): void
    {
        self::assertSame('user', Role::User->value);
        self::assertSame('assistant', Role::Assistant->value);
    }
}
