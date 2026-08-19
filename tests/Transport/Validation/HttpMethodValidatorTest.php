<?php

namespace Alcedo\Rml\McpServer\Tests\Transport\Validation;

use Alcedo\Rml\McpServer\Exception\UnsupportedHttpMethodException;
use Alcedo\Rml\McpServer\Transport\Validation\HttpMethodValidator;
use Nyholm\Psr7\Request;
use PHPUnit\Framework\TestCase;

class HttpMethodValidatorTest extends TestCase
{
    public function testAllowsDefaultMethod(): void
    {
        $validator = new HttpMethodValidator();

        $validator->validate(new Request('POST', '/mcp'));

        $this->addToAssertionCount(1);
    }

    public function testIsCaseInsensitive(): void
    {
        $validator = new HttpMethodValidator();

        $validator->validate(new Request('post', '/mcp'));

        $this->addToAssertionCount(1);
    }

    public function testAllowsCustomMethods(): void
    {
        $validator = new HttpMethodValidator(['GET', 'POST']);

        $validator->validate(new Request('GET', '/mcp'));

        $this->addToAssertionCount(1);
    }

    public function testRejectsDisallowedMethod(): void
    {
        $validator = new HttpMethodValidator();

        try {
            $validator->validate(new Request('GET', '/mcp'));
            self::fail('Expected UnsupportedHttpMethodException was not thrown.');
        } catch (UnsupportedHttpMethodException $exception) {
            self::assertSame(
                'HTTP method "GET" is not allowed. Allowed methods: POST.',
                $exception->getMessage()
            );
            self::assertSame(405, $exception->getHttpCode());
            self::assertSame(['method' => 'GET', 'allowedMethods' => ['POST']], $exception->getData());
        }
    }
}
