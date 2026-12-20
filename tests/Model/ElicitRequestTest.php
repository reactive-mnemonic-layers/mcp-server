<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\ElicitRequest;
use Alcedo\Rml\McpServer\Result\InputRequestsResult;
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
        $this->expectExceptionMessageIs('Elicitation requested schema must be a JSON Schema object');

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

    public function testAFormWithoutFieldsHasAnObjectOfProperties(): void
    {
        $request = ElicitRequest::form('Go on?', ['type' => 'object', 'properties' => []]);

        self::assertStringContainsString('"requestedSchema":{"type":"object","properties":{}}', json_encode($request));
    }

    public function testNestsCorrectlyInsideAnInputRequestsResult(): void
    {
        // The intended integration point: a MultiRoundTripRequest tool, prompt, or
        // resources container pauses execution by returning an InputRequestsResult
        // (instead of its usual value) whose "inputRequests" map carries one or more
        // ElicitRequest instances, keyed by whatever name the caller chooses to
        // correlate the client's eventual response.
        $schema = ['type' => 'object', 'properties' => ['confirmed' => ['type' => 'boolean']]];
        $result = new InputRequestsResult(
            ['confirmation' => ElicitRequest::form('Please confirm', $schema)],
            'request-state'
        );

        self::assertSame([
            'resultType' => 'input_required',
            'inputRequests' => [
                'confirmation' => [
                    'method' => 'elicitation/create',
                    'params' => [
                        'mode' => 'form',
                        'message' => 'Please confirm',
                        'requestedSchema' => $schema,
                    ],
                ],
            ],
            'requestState' => 'request-state',
        ], json_decode(json_encode($result), true));
    }
}
