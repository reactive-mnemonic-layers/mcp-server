<?php

namespace Alcedo\Rml\McpServer\Tests\Transport\Validation;

use Alcedo\Rml\McpServer\Exception\MissingHeaderException;
use Alcedo\Rml\McpServer\Exception\UnsupportedContentTypeException;
use Alcedo\Rml\McpServer\Transport\Validation\ContentTypeValidator;
use Nyholm\Psr7\Request;
use PHPUnit\Framework\TestCase;

class ContentTypeValidatorTest extends TestCase
{
    public function testAllowsSupportedContentType(): void
    {
        $validator = new ContentTypeValidator();

        $validator->validate(new Request('POST', '/mcp', ['Content-Type' => 'application/json']));

        $this->addToAssertionCount(1);
    }

    public function testIgnoresCharsetSuffix(): void
    {
        $validator = new ContentTypeValidator();

        $validator->validate(new Request('POST', '/mcp', ['Content-Type' => 'application/json; charset=utf-8']));

        $this->addToAssertionCount(1);
    }

    public function testRejectsMissingHeader(): void
    {
        $validator = new ContentTypeValidator();

        try {
            $validator->validate(new Request('POST', '/mcp'));
            self::fail('Expected MissingHeaderException was not thrown.');
        } catch (MissingHeaderException $exception) {
            self::assertSame('The "Content-Type" header is required.', $exception->getMessage());
            self::assertSame(400, $exception->getHttpCode());
            self::assertSame(['header' => 'Content-Type'], $exception->getData());
        }
    }

    public function testRejectsUnsupportedContentType(): void
    {
        $validator = new ContentTypeValidator();

        try {
            $validator->validate(new Request('POST', '/mcp', ['Content-Type' => 'text/plain']));
            self::fail('Expected UnsupportedContentTypeException was not thrown.');
        } catch (UnsupportedContentTypeException $exception) {
            self::assertSame(
                'Unsupported Content-Type "text/plain". Supported: application/json.',
                $exception->getMessage()
            );
            self::assertSame(415, $exception->getHttpCode());
            self::assertSame(
                ['contentType' => 'text/plain', 'supportedContentTypes' => ['application/json']],
                $exception->getData()
            );
        }
    }
}
