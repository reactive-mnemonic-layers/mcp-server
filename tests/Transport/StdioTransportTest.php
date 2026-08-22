<?php

namespace Alcedo\Rml\McpServer\Tests\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

class StdioTransportTest extends TestCase
{
    private $input;

    private $output;

    private StdioTransport $transport;

    private LoggerInterface|MockObject $logger;

    protected function setUp(): void
    {
        $this->input = fopen('php://memory', 'w+');
        $this->output = fopen('php://temp', 'w+');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->transport = new StdioTransport($this->input, $this->output, $this->logger);
    }

    public function testValidateInputRejectsNonResource(): void
    {
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'The input stream must be of type resource');

        $transport = new StdioTransport('not-a-resource', $this->output, $this->logger);

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessageIs('Internal error');
        $transport->validateInput();
    }

    public function testValidateInputRejectsNonReadableStream(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'stdio-transport-test-');
        $writeOnly = fopen($path, 'w');

        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'The input is not readable');

        $transport = new StdioTransport($writeOnly, $this->output, $this->logger);

        try {
            $this->expectException(ErrorException::class);
            $this->expectExceptionMessageIs('Internal error');
            $transport->validateInput();
        } finally {
            fclose($writeOnly);
            unlink($path);
        }
    }

    public function testValidateInputPassesForAReadableResource(): void
    {
        $this->logger->expects($this->never())->method('log');

        $this->transport->validateInput();

        $this->addToAssertionCount(1);
    }

    public function testReadInvalidInputStream(): void
    {
        $this->logger->expects($this->never())->method('log');
        fclose($this->input);
        $this->expectException(InputReadFailedException::class);
        $this->expectExceptionMessageIs('Input stream is invalid');
        $this->transport->read();
    }

    public function testReadEmptyInput(): void
    {
        fwrite($this->input, '');
        $this->logger->expects($this->never())->method('log');
        $this->expectException(InputReadFailedException::class);
        $this->expectExceptionMessageIs('Input is empty');
        $this->transport->read();
    }

    public function testReadInvalidJsonInput(): void
    {
        fwrite($this->input, '{not a JSON string');
        rewind($this->input);
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'Invalid JSON: Syntax error');
        $this->expectException(InputReadFailedException::class);
        $this->expectExceptionMessageIs('Input is empty');
        $this->transport->read();
    }

    public function testReadValidInputRequest(): void
    {
        $jsonRequest = new Request('test_method', ['a' => 1, 'b' => 2], 'req-id');
        $inputString = json_encode($jsonRequest);
        fwrite($this->input, $inputString);
        rewind($this->input);
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::DEBUG, 'Bytes read from input: ' . strlen($inputString)+2);
        $request = $this->transport->read();
        $this->assertInstanceOf(Request::class, $request);
        $this->assertJsonStringEqualsJsonString($inputString, json_encode($request));
    }

    public function testReadValidInputBatchRequest(): void
    {
        $jsonRequest = [
            new Request('test_method', ['a' => 1, 'b' => 2], 'req-id'),
            new Request('test_method_2', ['a' => 1, 'b' => 2], 'req-id-2'),
        ];
        $inputString = implode(PHP_EOL, array_map('json_encode', $jsonRequest));
        fwrite($this->input, $inputString);
        rewind($this->input);
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::DEBUG, 'Bytes read from input: ' . strlen($inputString)+2);
        $request = $this->transport->read();
        $this->assertInstanceOf(BatchRequest::class, $request);
        $this->assertJsonStringEqualsJsonString(json_encode($jsonRequest), json_encode($request));
    }

    public function testWriteInvalidOutputStream(): void
    {
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'Output stream is invalid');
        fclose($this->output);
        $this->expectException(OutputWriteFailedException::class);
        $this->expectExceptionMessageIs('Output stream is invalid');
        $this->transport->write(new Response());
    }

    public function testWriteInvalidJsonOutput(): void
    {
        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('jsonSerialize')
            ->willReturn(['value' => INF]);
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'Cannot serialize output to JSON: Inf and NaN cannot be JSON encoded');
        $this->expectException(OutputWriteFailedException::class);
        $this->expectExceptionMessageIs('Cannot serialize output to JSON: Inf and NaN cannot be JSON encoded');
        $this->transport->write($response);
    }

    public function testWriteErrorToStream(): void
    {
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'Cannot write to output stream');
        fclose($this->output);
        $this->output = fopen('php://temp', 'r');
        $this->transport = new StdioTransport($this->input, $this->output, $this->logger);
        $this->expectException(OutputWriteFailedException::class);
        $this->expectExceptionMessageIs('Cannot write to output stream');
        $this->transport->write(new Response());
    }

    public function testWriteToOutputSuccessfully(): void
    {
        $response = new Response(result: 'asd', id: 'test-id');
        $json = json_encode($response);
        $length = strlen($json);

        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::DEBUG, sprintf('Successfully write %d bytes', $length));
        $bytes = $this->transport->write($response);
        $this->assertEquals($length, $bytes);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->input)) {
            fclose($this->input);
        }
        if (is_resource($this->output)) {
            fclose($this->output);
        }
    }
}
