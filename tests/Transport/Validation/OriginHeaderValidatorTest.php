<?php

namespace Alcedo\Rml\McpServer\Tests\Transport\Validation;

use Alcedo\Rml\McpServer\Exception\OriginNotAllowedException;
use Alcedo\Rml\McpServer\Transport\Validation\OriginHeaderValidator;
use Nyholm\Psr7\Request;
use PHPUnit\Framework\TestCase;

class OriginHeaderValidatorTest extends TestCase
{
    public function testAllowsAMissingOriginHeader(): void
    {
        $validator = new OriginHeaderValidator();

        $validator->validate(new Request('POST', '/mcp', ['Host' => 'example.com']));

        $this->addToAssertionCount(1);
    }

    public function testAllowsASameOriginRequestByDefault(): void
    {
        $validator = new OriginHeaderValidator();

        $validator->validate(new Request('POST', '/mcp', [
            'Host' => 'example.com',
            'Origin' => 'https://example.com',
        ]));

        $this->addToAssertionCount(1);
    }

    public function testAllowsASameOriginRequestWithMatchingPorts(): void
    {
        $validator = new OriginHeaderValidator();

        $validator->validate(new Request('POST', '/mcp', [
            'Host' => 'example.com:8080',
            'Origin' => 'https://example.com:8080',
        ]));

        $this->addToAssertionCount(1);
    }

    public function testAllowsSameOriginWhenHttpsImplicitPortMatchesExplicit443(): void
    {
        $validator = new OriginHeaderValidator();

        $validator->validate(new Request('POST', '/mcp', [
            'Host' => 'example.com:443',
            'Origin' => 'https://example.com',
        ]));

        $this->addToAssertionCount(1);
    }

    public function testAllowsSameOriginWhenHttpImplicitPortMatchesExplicit80(): void
    {
        $validator = new OriginHeaderValidator();

        $validator->validate(new Request('POST', '/mcp', [
            'Host' => 'example.com:80',
            'Origin' => 'http://example.com',
        ]));

        $this->addToAssertionCount(1);
    }

    public function testAllowsSameOriginForAMatchingIpv6Literal(): void
    {
        $validator = new OriginHeaderValidator();

        $validator->validate(new Request('POST', '/mcp', [
            'Host' => '[::1]:8080',
            'Origin' => 'https://[::1]:8080',
        ]));

        $this->addToAssertionCount(1);
    }

    public function testRejectsADifferentIpv6Literal(): void
    {
        $validator = new OriginHeaderValidator();

        try {
            $validator->validate(new Request('POST', '/mcp', [
                'Host' => '[::2]:8080',
                'Origin' => 'https://[::1]:8080',
            ]));
            self::fail('Expected OriginNotAllowedException was not thrown.');
        } catch (OriginNotAllowedException $exception) {
            self::assertSame(['origin' => 'https://[::1]:8080'], $exception->getData());
        }
    }

    public function testRejectsAMalformedOriginWithNoParseableHost(): void
    {
        $validator = new OriginHeaderValidator();

        try {
            $validator->validate(new Request('POST', '/mcp', [
                'Host' => 'example.com',
                'Origin' => 'not-a-valid-origin',
            ]));
            self::fail('Expected OriginNotAllowedException was not thrown.');
        } catch (OriginNotAllowedException $exception) {
            self::assertSame(['origin' => 'not-a-valid-origin'], $exception->getData());
        }
    }

    public function testRejectsACrossOriginRequestByDefault(): void
    {
        $validator = new OriginHeaderValidator();

        try {
            $validator->validate(new Request('POST', '/mcp', [
                'Host' => 'example.com',
                'Origin' => 'https://evil.example',
            ]));
            self::fail('Expected OriginNotAllowedException was not thrown.');
        } catch (OriginNotAllowedException $exception) {
            self::assertSame('Origin "https://evil.example" is not allowed.', $exception->getMessage());
            self::assertSame(403, $exception->getHttpCode());
            self::assertSame(['origin' => 'https://evil.example'], $exception->getData());
        }
    }

    public function testRejectsMismatchedPortsOnAnOtherwiseSameHost(): void
    {
        $validator = new OriginHeaderValidator();

        try {
            $validator->validate(new Request('POST', '/mcp', [
                'Host' => 'example.com:8080',
                'Origin' => 'https://example.com:9090',
            ]));
            self::fail('Expected OriginNotAllowedException was not thrown.');
        } catch (OriginNotAllowedException $exception) {
            self::assertSame(['origin' => 'https://example.com:9090'], $exception->getData());
        }
    }

    public function testAllowsAnOriginFromTheConfiguredAllowList(): void
    {
        $validator = new OriginHeaderValidator(['https://trusted.example']);

        $validator->validate(new Request('POST', '/mcp', [
            'Host' => 'example.com',
            'Origin' => 'https://trusted.example',
        ]));

        $this->addToAssertionCount(1);
    }

    public function testRejectsAnOriginNotInTheConfiguredAllowList(): void
    {
        $validator = new OriginHeaderValidator(['https://trusted.example']);

        try {
            $validator->validate(new Request('POST', '/mcp', [
                'Host' => 'example.com',
                'Origin' => 'https://example.com',
            ]));
            self::fail('Expected OriginNotAllowedException was not thrown.');
        } catch (OriginNotAllowedException $exception) {
            self::assertSame(['origin' => 'https://example.com'], $exception->getData());
        }
    }
}
