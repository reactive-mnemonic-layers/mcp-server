<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\ElicitRequest;
use PHPUnit\Framework\TestCase;

class ElicitRequestTest extends TestCase
{
    public function testFormBuildsAFormModeRequest(): void
    {
        $schema = ['type' => 'object', 'properties' => ['answer' => ['type' => 'string']]];
        $request = ElicitRequest::form('Please confirm', $schema);

        self::assertSame([
            'method' => 'elicitation/create',
            'params' => [
                'mode' => 'form',
                'message' => 'Please confirm',
                'requestedSchema' => $schema,
            ],
        ], $request->jsonSerialize());
    }

    public function testFormRejectsANonObjectSchema(): void
    {
        $this->expectException(ValidationException::class);

        ElicitRequest::form('Please confirm', ['type' => 'string']);
    }

    public function testUrlBuildsAUrlModeRequest(): void
    {
        $request = ElicitRequest::url('Please authorize', 'https://example.com/authorize');

        self::assertSame([
            'method' => 'elicitation/create',
            'params' => [
                'mode' => 'url',
                'message' => 'Please authorize',
                'url' => 'https://example.com/authorize',
            ],
        ], $request->jsonSerialize());
    }

    public function testUrlRejectsAnEmptyUrl(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Elicitation request url must not be empty');

        ElicitRequest::url('Please authorize', '   ');
    }
}
