<?php

namespace Alcedo\Rml\McpServer\Tests\Transport;

use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Exception\BatchRequestNotSupportedException;
use Alcedo\Rml\McpServer\Exception\EndOfInputException;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\InvalidRequestException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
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

    public function testReadThrowsEndOfInputExceptionOnEmptyInput(): void
    {
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::DEBUG, 'Input stream reached end-of-file');

        $this->expectException(EndOfInputException::class);
        $this->expectExceptionMessageIs('Input stream reached end-of-file');
        $this->transport->read();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadSkipsBlankLinesBeforeAMessage(): void
    {
        $jsonRequest = new Request('test_method', ['a' => 1], 'req-id');
        fwrite($this->input, "\n\n" . json_encode($jsonRequest) . "\n");
        rewind($this->input);

        $request = $this->transport->read();

        $this->assertInstanceOf(Request::class, $request);
        $this->assertSame('req-id', $request->id());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadThrowsEndOfInputExceptionWhenOnlyBlankLinesRemain(): void
    {
        fwrite($this->input, "\n\n   \n");
        rewind($this->input);

        $this->expectException(EndOfInputException::class);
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
        $this->expectExceptionMessageIs('Invalid JSON: Syntax error');
        $this->transport->read();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadValidInputRequest(): void
    {
        $jsonRequest = new Request('test_method', ['a' => 1, 'b' => 2], 'req-id');
        $inputString = json_encode($jsonRequest);
        fwrite($this->input, $inputString);
        rewind($this->input);
        $loggedMessages = [];
        $this->logger->method('log')->willReturnCallback(
            function (string $level, string $message) use (&$loggedMessages): void {
                $loggedMessages[] = $message;
            }
        );

        $request = $this->transport->read();

        $this->assertInstanceOf(Request::class, $request);
        $this->assertJsonStringEqualsJsonString($inputString, json_encode($request));
        $this->assertContains('Bytes read from input: ' . strlen($inputString), $loggedMessages);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadReturnsOneMessagePerCallForMultipleLines(): void
    {
        $first = new Request('first_method', [], 'req-1');
        $second = new Request('second_method', [], 'req-2');
        fwrite($this->input, json_encode($first) . "\n" . json_encode($second) . "\n");
        rewind($this->input);

        $firstRead = $this->transport->read();
        $secondRead = $this->transport->read();

        $this->assertSame('req-1', $firstRead->id());
        $this->assertSame('req-2', $secondRead->id());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadThenEndOfInputAfterTheLastLine(): void
    {
        $request = new Request('test_method', [], 'req-1');
        fwrite($this->input, json_encode($request) . "\n");
        rewind($this->input);

        $this->transport->read();

        $this->expectException(EndOfInputException::class);
        $this->transport->read();
    }

    public function testReadRejectsABatchRequest(): void
    {
        $batch = [
            ['jsonrpc' => '2.0', 'method' => 'first', 'id' => 1],
            ['jsonrpc' => '2.0', 'method' => 'second', 'id' => 2],
        ];
        fwrite($this->input, json_encode($batch));
        rewind($this->input);

        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'Batch request rejected: every message must be its own line');

        try {
            $this->transport->read();
            self::fail('Expected BatchRequestNotSupportedException was not thrown.');
        } catch (BatchRequestNotSupportedException $exception) {
            self::assertStringContainsString('its own line', $exception->getMessage());
        }
    }

    public function testReadRejectsAnInvalidRequest(): void
    {
        fwrite($this->input, json_encode(['id' => 'test-id']) . "\n");
        rewind($this->input);

        $message = 'Invalid request: The "jsonrpc" member must be "2.0"';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessageIs('Invalid Request');
        $this->transport->read();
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

    public function testWriteReplacesAResponseThatCannotBeEncodedByAnInternalError(): void
    {
        $this->logger->expects($this->exactly(2))->method('log');

        $this->transport->write(new Response(result: ['value' => INF], id: 'a'));

        rewind($this->output);
        self::assertSame(
            '{"jsonrpc":"2.0","id":"a","error":{"code":-32603,"message":"Internal error"}}' . "\n",
            stream_get_contents($this->output)
        );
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
        $length = strlen($json) + 1; // + the trailing "\n"

        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::DEBUG, sprintf('Successfully write %d bytes', $length));
        $bytes = $this->transport->write($response);
        $this->assertEquals($length, $bytes);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testWriteAppendsANewlineSoSequentialResponsesStayDelimited(): void
    {
        $this->transport->write(new Response(result: 'first', id: 1));
        $this->transport->write(new Response(result: 'second', id: 2));

        rewind($this->output);
        $lines = explode("\n", trim(stream_get_contents($this->output), "\n"));

        $this->assertCount(2, $lines);
        $this->assertSame(1, json_decode($lines[0], true)['id']);
        $this->assertSame(2, json_decode($lines[1], true)['id']);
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
