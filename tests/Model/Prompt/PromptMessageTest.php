<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Prompt;

use Alcedo\Rml\McpServer\Model\Content\TextContent;
use Alcedo\Rml\McpServer\Model\Prompt\PromptMessage;
use Alcedo\Rml\McpServer\Role;
use PHPUnit\Framework\TestCase;

class PromptMessageTest extends TestCase
{
    public function testJsonSerialize(): void
    {
        $message = new PromptMessage(Role::User, new TextContent('hello'));

        self::assertSame([
            'role' => 'user',
            'content' => ['type' => 'text', 'text' => 'hello'],
        ], json_decode(json_encode($message), true));
    }
}
