<?php

namespace Alcedo\Rml\McpServer\Tests\Transport;

use Alcedo\Rml\JsonRpc\DTO\Error;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\MissingHeaderException;
use Alcedo\Rml\McpServer\Exception\NotAcceptableException;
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
    public function testReadWithUpstreamErrorResponse(): void
    {
        $this->inputStream->expects($this->once())
            ->method('getContents')
            ->willReturn(json_encode(['id' => 'test-id']));

        $this->request->expects($this->once())
            ->method('getBody')
            ->willReturn($this->inputStream);

        $message = 'Error occurred when reading the request: Invalid Request';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(InputReadFailedException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport()->read();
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
        $response = new Response(error: $error);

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
        $response = new Response(error: $error);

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
        $response = new Response(error: $error);

        $this->response->expects($this->never())->method('withStatus');

        $this->transport()->validatePostExecution($response);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePostExecutionIgnoresSuccessfulResponses(): void
    {
        $response = new Response(result: 'ok');

        $this->response->expects($this->never())->method('withStatus');

        $this->transport()->validatePostExecution($response);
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
        $response = new Response(error: $error);

        $this->response->expects($this->once())->method('withStatus')->with(404)->willReturn($updatedResponse);

        $transport = $this->transport();
        $transport->validatePostExecution($response);

        self::assertSame($updatedResponse, $transport->getOutput());
    }
}
