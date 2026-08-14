<?php

namespace Alcedo\Rml\McpServer\Tests\Model\Tool;

use Alcedo\Rml\McpServer\Model\Tool\ToolAnnotations;
use PHPUnit\Framework\TestCase;

class ToolAnnotationsTest extends TestCase
{
    public function testJsonSerializeOmitsUnsetFields(): void
    {
        self::assertSame([], (new ToolAnnotations())->jsonSerialize());
    }

    public function testJsonSerializeIncludesSetFields(): void
    {
        $annotations = new ToolAnnotations(
            title: 'Search',
            readOnlyHint: true,
            destructiveHint: false,
            idempotentHint: true,
            openWorldHint: false
        );

        self::assertSame([
            'title' => 'Search',
            'readOnlyHint' => true,
            'destructiveHint' => false,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ], $annotations->jsonSerialize());
    }
}
