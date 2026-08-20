<?php

namespace Alcedo\Rml\McpServer\Tests\Transport;

use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\MissingHeaderException;
use Alcedo\Rml\McpServer\Exception\NotAcceptableException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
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
    private HttpTransport $transport;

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
        $this->transport = new HttpTransport($this->logger);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadInputWithInvalidJSON(): void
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
        $this->transport->readInput($this->request);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadInput(): void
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

        $result = $this->transport->readInput($this->request);
        $this->assertEquals($request, $result);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadInputWithNonRequestInterfaceInput(): void
    {
        $message = 'The input must be an instance of ' . RequestInterface::class;
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(InputReadFailedException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport->readInput('not-a-request');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadInputWithUpstreamErrorResponse(): void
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
        $this->transport->readInput($this->request);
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
        $this->transport->writeOutput(new Response(), $this->response);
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
        $this->transport->writeOutput(new Response(), $this->response);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testWriteOutput(): void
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

        $outputBytes = $this->transport->writeOutput($response, $this->response);

        $this->assertEquals($bytes, $outputBytes);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testWriteOutputWithNonResponseInterfaceOutput(): void
    {
        $message = 'Output is not a valid response object';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(OutputWriteFailedException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport->writeOutput(new Response(), 'not-a-response');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateRequestPassesForAValidRequest(): void
    {
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::DEBUG, 'Request is validated', []);

        $this->transport->validateRequest(new HttpRequest('POST', '/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]));

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateRequestRejectsDisallowedMethod(): void
    {
        $message = 'HTTP method "GET" is not allowed. Allowed methods: POST.';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(UnsupportedHttpMethodException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport->validateRequest(new HttpRequest('GET', '/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateRequestRejectsMissingContentType(): void
    {
        $message = 'The "Content-Type" header is required.';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(MissingHeaderException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport->validateRequest(new HttpRequest('POST', '/mcp', ['Accept' => 'application/json']));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateRequestRejectsUnsupportedContentType(): void
    {
        $message = 'Unsupported Content-Type "text/plain". Supported: application/json.';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(UnsupportedContentTypeException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport->validateRequest(new HttpRequest('POST', '/mcp', [
            'Content-Type' => 'text/plain',
            'Accept' => 'application/json',
        ]));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateRequestRejectsUnacceptableAcceptHeader(): void
    {
        $message = 'None of the requested media types "text/plain" are supported. Supported: application/json.';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(NotAcceptableException::class);
        $this->expectExceptionMessageIs($message);
        $this->transport->validateRequest(new HttpRequest('POST', '/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'text/plain',
        ]));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateRequestUsesInjectedValidators(): void
    {
        $request = new HttpRequest('POST', '/mcp');
        $validator = $this->createMock(RequestValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->with($request);

        $transport = new HttpTransport($this->logger, [$validator]);
        $transport->validateRequest($request);

        $this->addToAssertionCount(1);
    }
}
