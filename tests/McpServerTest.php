<?php

namespace Alcedo\Rml\McpServer\Tests;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Contract\Transport;
use Alcedo\Rml\McpServer\Exception\EndOfInputException;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Alcedo\Rml\McpServer\Exception\UnsupportedHttpMethodException;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class McpServerTest extends TestCase
{
    private ServerProcedure $serverProcedure;

    private ToolsProcedure $toolsProcedure;

    private PromptsContainer|MockObject $promptsContainer;

    private McpProtocol $procedures;

    private Transport|MockObject $transport;

    private McpServer $mcpServer;

    protected function setUp(): void
    {
        $this->serverProcedure = new ServerProcedure();
        $this->toolsProcedure = new ToolsProcedure($this->createMock(ToolsContainer::class));
        $this->promptsContainer = $this->createMock(PromptsContainer::class);
        $promptsProcedure = new PromptsProcedure($this->promptsContainer);
        $resourcesProcedure = new ResourcesProcedure($this->createMock(ResourcesContainer::class));

        $services = [
            ServerProcedure::class => $this->serverProcedure,
            ToolsProcedure::class => $this->toolsProcedure,
            PromptsProcedure::class => $promptsProcedure,
            ResourcesProcedure::class => $resourcesProcedure,
        ];
        $provider = $this->createMock(ContainerInterface::class);
        $provider->method('has')->willReturnCallback(static fn (string $id): bool => array_key_exists($id, $services));
        $provider->method('get')->willReturnCallback(static fn (string $id) => $services[$id]);

        $this->procedures = new McpProtocol(
            $this->serverProcedure,
            $this->toolsProcedure,
            $promptsProcedure,
            $resourcesProcedure,
            $provider
        );

        $this->transport = $this->createMock(Transport::class);
        $this->mcpServer = new McpServer($this->procedures, new RequestFactory());
        $this->mcpServer->withTransport($this->transport);
    }

    private function discoverRequest(): Request
    {
        return new Request('server/discover', [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
                'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
            ],
        ], 'request-1');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleThrowsWhenNoTransportIsSet(): void
    {
        $mcpServer = new McpServer($this->procedures, new RequestFactory());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIs('No server transport set');

        $mcpServer->handle(new Server('test-server', '1.0.0'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleExecutesTheRequestAgainstTheGivenServer(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $request = $this->discoverRequest();

        $this->transport->expects($this->once())->method('validateInput');
        $this->transport->expects($this->once())->method('read')->willReturn($request);
        $this->transport->expects($this->once())->method('validatePreExecution')->with($request);
        $this->transport->expects($this->once())->method('validatePostExecution');
        $this->transport->expects($this->once())->method('write');

        $response = $this->mcpServer->handle($server);

        $this->assertFalse($response->isError());
        $this->assertSame('request-1', $response->id());
        $this->assertSame($server, $this->serverProcedure->getServer());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleReportsAnUnsupportedProtocolVersionWithItsOwnErrorCode(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $request = new Request('server/discover', [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '1999-01-01',
                'io.modelcontextprotocol/clientCapabilities' => [],
            ],
        ], 'request-1');

        $this->transport->method('read')->willReturn($request);
        $this->transport->expects($this->once())->method('write');

        $response = $this->mcpServer->handle($server);

        $this->assertTrue($response->isError());
        $this->assertSame(-32022, $response->error()->code());
        $this->assertSame('Unsupported protocol version', $response->error()->message());
        $this->assertSame([
            'supported' => ['2026-06-01', McpProtocol::MCP_VERSION],
            'requested' => '1999-01-01',
        ], $response->error()->data());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleDoesNotWriteForANotification(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $request = new Request('server/discover', [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
                'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
            ],
        ]);

        $this->transport->method('read')->willReturn($request);
        $this->transport->expects($this->never())->method('write');

        $this->mcpServer->handle($server);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleInitializesTheProceduresOnlyOncePerServer(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $this->transport->method('read')->willReturn($this->discoverRequest());

        $this->mcpServer->handle($server);
        $this->mcpServer->handle($server);

        $this->assertSame($server, $this->serverProcedure->getServer());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInDevModeExposesTheOriginalExceptionAsErrorData(): void
    {
        $this->promptsContainer->method('get')->willThrowException(new \RuntimeException('boom'));
        $this->mcpServer->inDevMode();

        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $request = new Request('prompts/get', [
            'name' => 'summarize',
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
                'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
            ],
        ], 'request-1');
        $this->transport->method('read')->willReturn($request);

        $response = $this->mcpServer->handle($server);

        $this->assertTrue($response->isError());
        $this->assertSame('boom', $response->error()->data()['message']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInDevModeReturnsSelfForFluentChaining(): void
    {
        $this->assertSame($this->mcpServer, $this->mcpServer->inDevMode());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleConvertsAProcedureExceptionFromValidateInputIntoAWrittenErrorResponse(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $exception = UnsupportedHttpMethodException::forMethod('GET', ['POST']);
        $this->transport->method('validateInput')->willThrowException($exception);
        $this->transport->expects($this->never())->method('read');
        $this->transport->expects($this->once())->method('validatePostExecution');
        $this->transport->expects($this->once())->method('write');

        $response = $this->mcpServer->handle($server);

        $this->assertTrue($response->isError());
        $this->assertSame($exception, $response->error()->originalException());
        // Response::jsonSerialize() returns [] once isNotification() is true (id === null),
        // which would silently discard this error body - no request was ever read here, so
        // there is no real id to use, but the response must still not look like a notification.
        $this->assertFalse($response->isNotification());
        $this->assertArrayHasKey('error', $response->jsonSerialize());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleConvertsAnErrorExceptionFromValidatePreExecutionIntoAWrittenErrorResponse(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $request = $this->discoverRequest();
        $exception = ErrorException::fromErrorCode(ErrorCodes::INVALID_PARAMS, null, ['reason' => 'missing _meta']);
        $this->transport->method('read')->willReturn($request);
        $this->transport->method('validatePreExecution')->willThrowException($exception);
        $this->transport->expects($this->once())->method('validatePostExecution');
        $this->transport->expects($this->once())->method('write');

        $response = $this->mcpServer->handle($server);

        $this->assertTrue($response->isError());
        $this->assertSame(ErrorCodes::INVALID_PARAMS->value, $response->error()->code());
        $this->assertSame($exception, $response->error()->originalException());
        // The request was read successfully (it has a real id), so the response must carry
        // it rather than falling back to the no-id placeholder.
        $this->assertSame('request-1', $response->id());
        $this->assertFalse($response->isNotification());
        $this->assertArrayHasKey('error', $response->jsonSerialize());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleConvertsAnInputReadFailureIntoAParseErrorResponse(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $this->transport->method('read')->willThrowException(
            new InputReadFailedException('Cannot parse request body')
        );
        $this->transport->expects($this->once())->method('validatePostExecution');
        $this->transport->expects($this->once())->method('write');

        $response = $this->mcpServer->handle($server);

        $this->assertTrue($response->isError());
        $this->assertSame(ErrorCodes::PARSE_ERROR->value, $response->error()->code());
        $this->assertFalse($response->isNotification());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInDevModeExposesTheOriginalExceptionForAnErrorExceptionCaughtFromValidation(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $this->transport->method('read')->willReturn($this->discoverRequest());
        $this->transport->method('validatePreExecution')->willThrowException(
            ErrorException::fromErrorCode(ErrorCodes::INVALID_PARAMS, null, ['reason' => 'missing _meta'])
        );

        $response = $this->mcpServer->inDevMode()->handle($server);

        $this->assertTrue($response->isError());
        // useExceptionAsData() only has an effect when the Error carries an originalException;
        // this would silently stay the plain ['reason' => ...] data instead if the
        // ErrorException branch never called setOriginalException().
        $this->assertSame('Invalid params', $response->error()->data()['message']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHandleAppliesDevModeToAnErrorResponseCaughtFromValidation(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $exception = UnsupportedHttpMethodException::forMethod('GET', ['POST']);
        $this->transport->method('validateInput')->willThrowException($exception);

        $response = $this->mcpServer->inDevMode()->handle($server);

        $this->assertTrue($response->isError());
        $this->assertSame($exception->getMessage(), $response->error()->data()['message']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testServeCallsHandleRepeatedlyUntilEndOfInput(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $this->transport->method('read')->willReturnOnConsecutiveCalls(
            $this->discoverRequest(),
            $this->discoverRequest(),
            self::throwException(new EndOfInputException('end of input'))
        );
        $this->transport->expects($this->exactly(2))->method('write');

        $this->mcpServer->serve($server);

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testServePropagatesAnExceptionHandleDoesNotCatch(): void
    {
        $server = new Server('test-server', '1.0.0', supportedVersions: ['2026-06-01']);
        $this->transport->method('read')->willReturn($this->discoverRequest());
        $this->transport->method('write')->willThrowException(
            new OutputWriteFailedException('output stream is broken')
        );

        $this->expectException(OutputWriteFailedException::class);

        $this->mcpServer->serve($server);
    }
}
