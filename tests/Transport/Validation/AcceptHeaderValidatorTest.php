<?php

namespace Alcedo\Rml\McpServer\Tests\Transport\Validation;

use Alcedo\Rml\McpServer\Exception\NotAcceptableException;
use Alcedo\Rml\McpServer\Transport\Validation\AcceptHeaderValidator;
use Nyholm\Psr7\Request;
use PHPUnit\Framework\TestCase;

class AcceptHeaderValidatorTest extends TestCase
{
    public function testAllowsMissingHeader(): void
    {
        $validator = new AcceptHeaderValidator();

        $validator->validate(new Request('POST', '/mcp'));

        $this->addToAssertionCount(1);
    }

    public function testAllowsWildcard(): void
    {
        $validator = new AcceptHeaderValidator();

        $validator->validate(new Request('POST', '/mcp', ['Accept' => '*/*']));

        $this->addToAssertionCount(1);
    }

    public function testAllowsSupportedMediaTypeAmongMultiple(): void
    {
        $validator = new AcceptHeaderValidator(['application/json', 'text/event-stream']);

        $validator->validate(new Request('POST', '/mcp', ['Accept' => 'application/json, text/event-stream']));

        $this->addToAssertionCount(1);
    }

    public function testRejectsUnsupportedMediaType(): void
    {
        $validator = new AcceptHeaderValidator();

        try {
            $validator->validate(new Request('POST', '/mcp', ['Accept' => 'text/plain']));
            self::fail('Expected NotAcceptableException was not thrown.');
        } catch (NotAcceptableException $exception) {
            self::assertSame(
                'None of the requested media types "text/plain" are supported. Supported: application/json.',
                $exception->getMessage()
            );
            self::assertSame(406, $exception->getHttpCode());
            self::assertSame(
                ['accept' => 'text/plain', 'supportedMediaTypes' => ['application/json']],
                $exception->getData()
            );
        }
    }
}
