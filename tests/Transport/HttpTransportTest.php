<?php

namespace Alcedo\Rml\McpServer\Tests\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\Error;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Exception\BatchRequestNotSupportedException;
use Alcedo\Rml\McpServer\Exception\HeaderMismatchException;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\InvalidRequestException;
use Alcedo\Rml\McpServer\Exception\MissingHeaderException;
use Alcedo\Rml\McpServer\Exception\NotAcceptableException;
use Alcedo\Rml\McpServer\Exception\OriginNotAllowedException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Alcedo\Rml\McpServer\Exception\ProcedureException;
use Alcedo\Rml\McpServer\Exception\UnsupportedContentTypeException;
use Alcedo\Rml\McpServer\Exception\UnsupportedHttpMethodException;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
use Alcedo\Rml\McpServer\Transport\Validation\RequestValidatorInterface;
use Nyholm\Psr7\Request as HttpRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

class HttpTransportTest extends TestCase
{
    private RequestInterface|MockObject $request;

    private ResponseInterface|MockObject $response;

    private StreamInterface|MockObject $inputStream;

    private StreamInterface|MockObject $outputStream;

    private LoggerInterface|MockObject $logger;

    protected function setUp(): void
    {
        $this->request = $this->createMock(RequestInterface::class);
        $this->inputStream = $this->createMock(StreamInterface::class);
        $this->response = $this->createMock(ResponseInterface::class);
        $this->outputStream = $this->createMock(StreamInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function transport(?array $validators = null): HttpTransport
    {
        return new HttpTransport($this->request, $this->response, $this->logger, $validators);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadWithInvalidJSON(): void
    {
        $this->inputStream->expects($this->once())
            ->method('getContents')
            ->willReturn('{invalid JSON');

        $this->request->expects($this->once())
            ->method('getBody')
            ->willReturn($this->inputStream);

        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'Cannot parse request body: Syntax error');

        $this->expectException(InputReadFailedException::class);
        $this->expectExceptionMessageIs('Cannot parse request body: Syntax error');
        $this->transport()->read();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRead(): void
    {
        $request = new Request('test-method', ['a' => 1], 'test-id');
        $this->inputStream->expects($this->once())
            ->method('getContents')
            ->willReturn(json_encode($request));

        $this->request->expects($this->once())
            ->method('getBody')
            ->willReturn($this->inputStream);

        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::DEBUG, 'Input read successfully', $request->jsonSerialize());

        $result = $this->transport()->read();
        $this->assertEquals($request, $result);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadRejectsAnInvalidRequest(): void
    {
        $this->inputStream->expects($this->once())
            ->method('getContents')
            ->willReturn(json_encode(['id' => 'test-id']));

        $this->request->expects($this->once())
            ->method('getBody')
            ->willReturn($this->inputStream);

        $message = 'Invalid request: The "jsonrpc" member must be "2.0"';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessageIs('Invalid Request');
        $this->transport()->read();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadRejectsABatchRequest(): void
    {
        $batch = [
            ['jsonrpc' => '2.0', 'method' => 'first', 'id' => 1],
            ['jsonrpc' => '2.0', 'method' => 'second', 'id' => 2],
        ];
        $this->inputStream->expects($this->once())
            ->method('getContents')
            ->willReturn(json_encode($batch));

        $this->request->expects($this->once())
            ->method('getBody')
            ->willReturn($this->inputStream);

        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'Batch request rejected: every message must be its own HTTP POST');

        try {
            $this->transport()->read();
            self::fail('Expected BatchRequestNotSupportedException was not thrown.');
        } catch (BatchRequestNotSupportedException $exception) {
            self::assertSame(400, $exception->getHttpCode());
        }
    }

    /**
     * @return Request A "tools/call" request with a valid `_meta` bag and the given arguments,
     *                 matching the headers set up by {@see self::mockHeaders()} by default.
     */
    private function toolCallRequest(array $arguments = ['q' => 'hello']): Request
    {
        return new Request('tools/call', [
            'name' => 'search',
            'arguments' => $arguments,
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => [],
            ],
        ], 'test-id');
    }

    /**
     * @param array<string, string> $overrides Header values to use instead of the defaults
     *                                          that match {@see self::toolCallRequest()}.
     *
     * @return void
     */
    private function mockHeaders(array $overrides = []): void
    {
        $headers = array_merge([
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => 'search',
        ], $overrides);
        $this->request->method('getHeaderLine')->willReturnMap(
            array_map(static fn (string $name, string $value): array => [$name, $value], array_keys($headers), $headers)
        );
        $this->request->method('getHeader')->willReturnCallback(
            static fn (string $name): array => ($headers[$name] ?? '') === '' ? [] : [$headers[$name]]
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionSkipsHeaderChecksForABatchRequest(): void
    {
        // read() always rejects batches before validatePreExecution() would see one in
        // practice, but the method still accepts Request|BatchRequest per the Transport
        // contract, so it must not crash trying to check headers against a batch.
        $this->transport()->validatePreExecution(new BatchRequest());

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionPassesWhenHeadersMatchTheBody(): void
    {
        $this->mockHeaders();

        $this->transport()->validatePreExecution($this->toolCallRequest());

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionRejectsAMissingProtocolVersionHeader(): void
    {
        $this->mockHeaders(['MCP-Protocol-Version' => '']);

        try {
            $this->transport()->validatePreExecution($this->toolCallRequest());
            self::fail('Expected HeaderMismatchException was not thrown.');
        } catch (HeaderMismatchException $exception) {
            self::assertSame(400, $exception->getHttpCode());
            self::assertSame(['header' => 'MCP-Protocol-Version'], $exception->getData());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionRejectsAMismatchedProtocolVersionHeader(): void
    {
        $this->mockHeaders(['MCP-Protocol-Version' => '2025-11-25']);

        try {
            $this->transport()->validatePreExecution($this->toolCallRequest());
            self::fail('Expected HeaderMismatchException was not thrown.');
        } catch (HeaderMismatchException $exception) {
            self::assertSame([
                'header' => 'MCP-Protocol-Version',
                'headerValue' => '2025-11-25',
                'bodyValue' => '2026-07-28',
            ], $exception->getData());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionRejectsAMissingMethodHeader(): void
    {
        $this->mockHeaders(['Mcp-Method' => '']);

        try {
            $this->transport()->validatePreExecution($this->toolCallRequest());
            self::fail('Expected HeaderMismatchException was not thrown.');
        } catch (HeaderMismatchException $exception) {
            self::assertSame(['header' => 'Mcp-Method'], $exception->getData());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionRejectsAMismatchedMethodHeader(): void
    {
        $this->mockHeaders(['Mcp-Method' => 'tools/list']);

        try {
            $this->transport()->validatePreExecution($this->toolCallRequest());
            self::fail('Expected HeaderMismatchException was not thrown.');
        } catch (HeaderMismatchException $exception) {
            self::assertSame([
                'header' => 'Mcp-Method',
                'headerValue' => 'tools/list',
                'bodyValue' => 'tools/call',
            ], $exception->getData());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionRejectsAMissingNameHeaderForToolsCall(): void
    {
        $this->mockHeaders(['Mcp-Name' => '']);

        try {
            $this->transport()->validatePreExecution($this->toolCallRequest());
            self::fail('Expected HeaderMismatchException was not thrown.');
        } catch (HeaderMismatchException $exception) {
            self::assertSame(['header' => 'Mcp-Name'], $exception->getData());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionRejectsAMismatchedNameHeader(): void
    {
        $this->mockHeaders(['Mcp-Name' => 'other-tool']);

        try {
            $this->transport()->validatePreExecution($this->toolCallRequest());
            self::fail('Expected HeaderMismatchException was not thrown.');
        } catch (HeaderMismatchException $exception) {
            self::assertSame([
                'header' => 'Mcp-Name',
                'headerValue' => 'other-tool',
                'bodyValue' => 'search',
            ], $exception->getData());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionSkipsTheNameHeaderForMethodsWithoutAName(): void
    {
        $this->mockHeaders(['Mcp-Method' => 'tools/list', 'Mcp-Name' => '']);
        $request = new Request('tools/list', [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => [],
            ],
        ], 'test-id');

        $this->transport()->validatePreExecution($request);

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionValidatesTheNameHeaderAgainstUriForResourcesRead(): void
    {
        $this->mockHeaders(['Mcp-Method' => 'resources/read', 'Mcp-Name' => 'file:///notes.txt']);
        $request = new Request('resources/read', [
            'uri' => 'file:///notes.txt',
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => [],
            ],
        ], 'test-id');

        $this->transport()->validatePreExecution($request);

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testWriteToNotWritableOutput(): void
    {
        $this->outputStream->expects($this->once())
            ->method('isWritable')
            ->willReturn(false);

        $this->response->expects($this->once())
            ->method('getBody')
            ->willReturn($this->outputStream);

        $message = 'Output is not writable';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);
        $this->expectException(OutputWriteFailedException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport()->write(new Response());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testWriteToNonEmptyStream(): void
    {
        $this->outputStream->expects($this->once())
            ->method('isWritable')
            ->willReturn(true);

        $this->outputStream->expects($this->once())
            ->method('getSize')
            ->willReturn(100);

        $this->response->expects($this->once())
            ->method('getBody')
            ->willReturn($this->outputStream);

        $message = 'Output stream is not empty';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);
        $this->expectException(OutputWriteFailedException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport()->write(new Response());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testWrite(): void
    {
        $response = new Response(result: 5, id: 'test-id');
        $content = json_encode($response);
        $bytes = strlen($content);

        $this->outputStream->expects($this->once())
            ->method('isWritable')
            ->willReturn(true);

        $this->outputStream->expects($this->once())
            ->method('getSize')
            ->willReturn(0);

        $this->outputStream->expects($this->once())
            ->method('isSeekable')
            ->willReturn(true);

        $this->outputStream->expects($this->once())
            ->method('tell')
            ->willReturn(1);

        $this->outputStream->expects($this->once())
            ->method('write')
            ->with($content)
            ->willReturn($bytes);

        $this->response->expects($this->once())
            ->method('getBody')
            ->willReturn($this->outputStream);

        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::DEBUG, sprintf('Successfully write %d bytes', $bytes));

        $outputBytes = $this->transport()->write($response);

        $this->assertEquals($bytes, $outputBytes);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateInputPassesForAValidRequest(): void
    {
        $this->request = new HttpRequest('POST', '/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]);

        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::DEBUG, 'Request is validated', []);

        $this->transport()->validateInput();

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateInputRejectsDisallowedMethod(): void
    {
        $this->request = new HttpRequest('GET', '/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]);

        $message = 'HTTP method "GET" is not allowed. Allowed methods: POST.';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(UnsupportedHttpMethodException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport()->validateInput();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateInputRejectsDnsRebindingByDefault(): void
    {
        $this->request = new HttpRequest('POST', '/mcp', [
            'Host' => 'evil.example',
            'Origin' => 'http://evil.example',
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]);

        $this->expectException(OriginNotAllowedException::class);
        $this->transport()->validateInput();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateInputRejectsMissingContentType(): void
    {
        $this->request = new HttpRequest('POST', '/mcp', ['Accept' => 'application/json']);

        $message = 'The "Content-Type" header is required.';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(MissingHeaderException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport()->validateInput();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateInputRejectsUnsupportedContentType(): void
    {
        $this->request = new HttpRequest('POST', '/mcp', [
            'Content-Type' => 'text/plain',
            'Accept' => 'application/json',
        ]);

        $message = 'Unsupported Content-Type "text/plain". Supported: application/json.';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(UnsupportedContentTypeException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport()->validateInput();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateInputRejectsUnacceptableAcceptHeader(): void
    {
        $this->request = new HttpRequest('POST', '/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'text/plain',
        ]);

        $message = 'None of the requested media types "text/plain" are supported. Supported: application/json.';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(NotAcceptableException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport()->validateInput();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateInputUsesInjectedValidators(): void
    {
        $this->request = new HttpRequest('POST', '/mcp');
        $validator = $this->createMock(RequestValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->with($this->request);

        $this->transport([$validator])->validateInput();

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePostExecutionSetsStatusFromProcedureException(): void
    {
        $procedureException = new ProcedureException('Not found', 0, [], 404);
        $error = new Error(-32000, 'Server error', null, $procedureException);
        $response = new Response(error: $error, id: 'test-id');

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(404)
            ->willReturn($this->response);

        $this->transport()->validatePostExecution($response);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePostExecutionSetsStatusRegardlessOfTheErrorCodesRange(): void
    {
        // Transport-level validators (e.g. HttpMethodValidator) throw with the
        // standard JSON-RPC "Invalid Request" code (-32600), outside the
        // -32099..-32000 server-error range. The HTTP status must still be
        // applied, since it comes from the original ProcedureException, not
        // from the error code's range.
        $procedureException = new ProcedureException('Bad request', 0, [], 400);
        $error = new Error(-32600, 'Invalid Request', null, $procedureException);
        $response = new Response(error: $error, id: 'test-id');

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(400)
            ->willReturn($this->response);

        $this->transport()->validatePostExecution($response);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePostExecutionIgnoresErrorsNotOriginatingFromAProcedureException(): void
    {
        $error = new Error(-32000, 'Server error', null, new \RuntimeException('boom'));
        $response = new Response(error: $error, id: 'test-id');

        $this->response->expects($this->never())->method('withStatus');

        $this->transport()->validatePostExecution($response);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePostExecutionIgnoresSuccessfulResponses(): void
    {
        $response = new Response(result: 'ok', id: 'test-id');

        $this->response->expects($this->never())->method('withStatus');

        $this->transport()->validatePostExecution($response);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePostExecutionSetsStatus202ForANotification(): void
    {
        $response = new Response(result: 'ok');

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(202)
            ->willReturn($this->response);

        $this->transport()->validatePostExecution($response);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePostExecutionSetsStatus404ForAnUnknownMethod(): void
    {
        $error = new Error(-32601, 'Method not found');
        $response = new Response(error: $error, id: 'test-id');

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(404)
            ->willReturn($this->response);

        $this->transport()->validatePostExecution($response);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePostExecutionSetsStatus400ForAnUnsupportedProtocolVersion(): void
    {
        $error = new Error(-32022, 'Unsupported protocol version');
        $response = new Response(error: $error, id: 'test-id');

        $this->response->expects($this->once())
            ->method('withStatus')
            ->with(400)
            ->willReturn($this->response);

        $this->transport()->validatePostExecution($response);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePostExecutionIgnoresBatchResponses(): void
    {
        $this->response->expects($this->never())->method('withStatus');

        $this->transport()->validatePostExecution(new BatchResponse());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetOutputReturnsTheOriginalResponseWhenUnchanged(): void
    {
        $transport = $this->transport();

        self::assertSame($this->response, $transport->getOutput());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetOutputReflectsTheStatusAppliedByValidatePostExecution(): void
    {
        $updatedResponse = $this->createMock(ResponseInterface::class);
        $procedureException = new ProcedureException('Not found', 0, [], 404);
        $error = new Error(-32000, 'Server error', null, $procedureException);
        $response = new Response(error: $error, id: 'test-id');

        $this->response->expects($this->once())->method('withStatus')->with(404)->willReturn($updatedResponse);

        $transport = $this->transport();
        $transport->validatePostExecution($response);

        self::assertSame($updatedResponse, $transport->getOutput());
    }
}
