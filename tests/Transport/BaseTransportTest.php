<?php

namespace Alcedo\Rml\McpServer\Tests\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchRequest;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Transport\StdioTransport;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

class BaseTransportTest extends TestCase
{
    private LoggerInterface|MockObject $logger;

    private StdioTransport $transport;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->transport = new StdioTransport(null, null, $this->logger);
    }

    private function validRequest(): Request
    {
        return new Request('test-method', [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
                'io.modelcontextprotocol/clientCapabilities' => [],
            ],
        ]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionPassesForAValidRequest(): void
    {
        $this->transport->validatePreExecution($this->validRequest());

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionPassesForAValidBatchRequest(): void
    {
        $batch = new BatchRequest([$this->validRequest(), $this->validRequest()]);

        $this->transport->validatePreExecution($batch);

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionRejectsMissingMeta(): void
    {
        $message = 'Request must has "_meta" parameter';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        try {
            $this->transport->validatePreExecution(new Request('test-method'));
            self::fail('Expected ErrorException was not thrown.');
        } catch (ErrorException $exception) {
            self::assertSame('Invalid params', $exception->getMessage());
            self::assertSame([
                'reason' => $message,
                'params' => [],
            ], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionRejectsMissingProtocolVersion(): void
    {
        $message = 'No protocol version specified in the request';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(ErrorException::class);

        $this->transport->validatePreExecution(new Request('test-method', [
            '_meta' => [
                'io.modelcontextprotocol/clientCapabilities' => [],
            ],
        ]));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionRejectsMissingClientCapabilities(): void
    {
        $message = 'No client capabilities specified in the request';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(ErrorException::class);

        $this->transport->validatePreExecution(new Request('test-method', [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
            ],
        ]));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionPassesWithoutClientInfo(): void
    {
        $this->transport->validatePreExecution(new Request('test-method', [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-06-01',
                'io.modelcontextprotocol/clientCapabilities' => [],
            ],
        ]));

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePreExecutionRejectsInvalidRequestWithinBatch(): void
    {
        $message = 'Request must has "_meta" parameter';
        $this->logger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, $message);

        $this->expectException(ErrorException::class);

        $batch = new BatchRequest([$this->validRequest(), new Request('test-method')]);
        $this->transport->validatePreExecution($batch);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidatePostExecutionIsANoOp(): void
    {
        $this->transport->validatePostExecution(new Response(result: 'ok'));

        $this->addToAssertionCount(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testWorksWithoutALogger(): void
    {
        $transport = new StdioTransport(null, null);

        $transport->validatePreExecution($this->validRequest());

        $this->addToAssertionCount(1);
    }
}
