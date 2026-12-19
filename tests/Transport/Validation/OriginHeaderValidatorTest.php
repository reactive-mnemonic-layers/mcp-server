<?php

namespace Alcedo\Rml\McpServer\Tests\Transport\Validation;

use Alcedo\Rml\McpServer\Exception\OriginNotAllowedException;
use Alcedo\Rml\McpServer\Transport\Validation\OriginHeaderValidator;
use Nyholm\Psr7\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OriginHeaderValidatorTest extends TestCase
{
    public function testAllowsAMissingOriginHeader(): void
    {
        $validator = new OriginHeaderValidator();

        $validator->validate(new Request('POST', '/mcp', ['Host' => 'example.com']));

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{string, string}> Host and Origin.
     */
    public static function loopbackOrigins(): array
    {
        return [
            'localhost' => ['localhost', 'http://localhost'],
            'other case' => ['LocalHost:8080', 'http://localhost:8080'],
            'with a port' => ['localhost:8080', 'https://localhost:8080'],
            'IPv4' => ['127.0.0.1:3000', 'http://127.0.0.1:3000'],
            'IPv6' => ['[::1]:3000', 'http://[::1]:3000'],
            'implicit http port' => ['localhost:80', 'http://localhost'],
            'implicit https port' => ['localhost:443', 'https://localhost'],
        ];
    }

    #[DataProvider('loopbackOrigins')]
    public function testAllowsAMatchingLoopbackOriginByDefault(string $host, string $origin): void
    {
        new OriginHeaderValidator()->validate(new Request('POST', '/mcp', ['Host' => $host, 'Origin' => $origin]));

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{string, string}> Host and Origin.
     */
    public static function foreignOrigins(): array
    {
        return [
            // What a browser sends after the domain was made to point to this machine.
            'rebound domain' => ['evil.example', 'http://evil.example'],
            'rebound domain with a port' => ['evil.example:3000', 'http://evil.example:3000'],
            'starts like a loopback name' => ['localhost.evil.example', 'http://localhost.evil.example'],
            'starts like a loopback address' => ['127.0.0.1.evil.example', 'http://127.0.0.1.evil.example'],
            'loopback name as user' => ['evil.example', 'http://localhost@evil.example'],
            'address in the network' => ['192.168.1.10:3000', 'http://192.168.1.10:3000'],
            'only the host is loopback' => ['localhost:3000', 'http://evil.example:3000'],
            'only the origin is loopback' => ['example.com', 'http://localhost'],
            'another loopback port' => ['localhost:3000', 'http://localhost:4000'],
            'another loopback host' => ['127.0.0.1:3000', 'http://localhost:3000'],
            'opaque' => ['localhost', 'null'],
            'no host header' => ['', 'http://localhost'],
        ];
    }

    #[DataProvider('foreignOrigins')]
    public function testRejectsAnyOtherOriginByDefault(string $host, string $origin): void
    {
        $this->expectException(OriginNotAllowedException::class);

        new OriginHeaderValidator()->validate(new Request('POST', '/mcp', ['Host' => $host, 'Origin' => $origin]));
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
                'Host' => 'localhost:8080',
                'Origin' => 'https://localhost:9090',
            ]));
            self::fail('Expected OriginNotAllowedException was not thrown.');
        } catch (OriginNotAllowedException $exception) {
            self::assertSame(['origin' => 'https://localhost:9090'], $exception->getData());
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

    public function testAServerOnAPublicDomainCanAllowItsOwnOrigin(): void
    {
        $request = new Request('POST', '/mcp', ['Host' => 'example.com', 'Origin' => 'https://example.com']);

        new OriginHeaderValidator(['https://example.com'])->validate($request);

        $this->addToAssertionCount(1);
    }

    public function testAnAllowListReplacesTheLoopbackOrigins(): void
    {
        $this->expectException(OriginNotAllowedException::class);

        new OriginHeaderValidator(['https://example.com'])
            ->validate(new Request('POST', '/mcp', ['Host' => 'localhost', 'Origin' => 'http://localhost']));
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
