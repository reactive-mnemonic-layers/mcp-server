<?php

namespace Alcedo\Rml\McpServer\Tests\Transport;

use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Alcedo\Rml\McpServer\Transport\HttpTransport;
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

        $this->logger->expects($this->never())
            ->method('log');

        $result = $this->transport->readInput($this->request);
        $this->assertEquals($request, $result);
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
}
