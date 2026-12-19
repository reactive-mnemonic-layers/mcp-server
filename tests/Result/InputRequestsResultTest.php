<?php

namespace Alcedo\Rml\McpServer\Tests\Result;

use Alcedo\Rml\McpServer\Exception\InvalidInputRequestsException;
use Alcedo\Rml\McpServer\Result\InputRequestsResult;
use PHPUnit\Framework\TestCase;

class InputRequestsResultTest extends TestCase
{
    public function testJsonSerializeNestsTheInputRequestsUnderTheirOwnKey(): void
    {
        $inputRequests = [
            'github_login' => [
                'method' => 'elicitation/create',
                'params' => ['mode' => 'form', 'message' => 'Please provide your GitHub username'],
            ],
        ];

        $result = new InputRequestsResult($inputRequests, 'opaque-state-token');

        self::assertSame([
            'resultType' => 'input_required',
            'inputRequests' => $inputRequests,
            'requestState' => 'opaque-state-token',
        ], $result->jsonSerialize());
    }

    public function testPropertiesOmitInputRequestsWhenEmpty(): void
    {
        $result = new InputRequestsResult([], 'opaque-state-token');

        self::assertSame(['requestState' => 'opaque-state-token'], $result->properties());
    }

    public function testPropertiesOmitRequestStateWhenEmpty(): void
    {
        $inputRequests = ['github_login' => ['method' => 'elicitation/create']];

        $result = new InputRequestsResult($inputRequests, '');

        self::assertSame(['inputRequests' => $inputRequests], $result->properties());
    }

    public function testEitherInputRequestsOrARequestStateIsRequired(): void
    {
        $this->expectException(InvalidInputRequestsException::class);

        new InputRequestsResult([], '');
    }
}
