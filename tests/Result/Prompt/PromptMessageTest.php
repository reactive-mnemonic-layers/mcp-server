<?php

namespace Alcedo\Rml\McpServer\Tests\Result\Prompt;

use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Model\Content\ContentTypes;
use Alcedo\Rml\McpServer\Result\Prompt\PromptMessage;
use Alcedo\Rml\McpServer\Role;
use PHPUnit\Framework\TestCase;

class PromptMessageTest extends TestCase
{
    public function testJsonSerializeReturnsNullWhenContentHasNotBeenBuilt(): void
    {
        $message = new PromptMessage(Role::User, 'hello');

        self::assertNull($message->jsonSerialize());
    }

    public function testBuildPromptMessageSetsContentWhenRoleMatches(): void
    {
        $message = new PromptMessage(Role::User, 'Hello {name}!');

        $message->buildPromptMessage(['name' => 'World']);

        self::assertSame([
            'role' => 'user',
            'content' => ['type' => 'text', 'text' => 'Hello World!'],
        ], json_decode(json_encode($message), true));
    }

    public function testBuildPromptMessageSkipsBuildingWhenRoleDoesNotMatch(): void
    {
        $message = new PromptMessage(Role::Assistant, 'Hello {name}!');

        $message->buildPromptMessage(['name' => 'World'], Role::User);

        self::assertNull($message->jsonSerialize());
    }

    public function testBuildPromptMessageUsesTheDefaultUserRoleWhenNoneIsGiven(): void
    {
        $message = new PromptMessage(Role::User, 'hello');

        $message->buildPromptMessage([]);

        self::assertNotNull($message->jsonSerialize());
    }

    public function testBuildPromptMessagePassesAnnotationsThroughToTheContent(): void
    {
        $annotations = new Annotations(priority: 0.5);
        $message = new PromptMessage(Role::User, 'hello');

        $message->buildPromptMessage([], Role::User, $annotations);

        self::assertSame([
            'role' => 'user',
            'content' => ['type' => 'text', 'text' => 'hello', 'annotations' => ['priority' => 0.5]],
        ], json_decode(json_encode($message), true));
    }

    public function testBuildPromptMessageBuildsTheConfiguredContentType(): void
    {
        $data = base64_encode('binary');
        $template = json_encode(['data' => $data, 'mimeType' => 'image/png']);
        $message = new PromptMessage(Role::User, $template, ContentTypes::IMAGE);

        $message->buildPromptMessage([]);

        self::assertSame([
            'role' => 'user',
            'content' => ['type' => 'image', 'data' => $data, 'mimeType' => 'image/png'],
        ], json_decode(json_encode($message), true));
    }
}
