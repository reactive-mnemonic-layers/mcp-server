<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Tests\Fixtures\RecordingLogger;
use Alcedo\Rml\McpServer\Model\PromptReference;
use Alcedo\Rml\McpServer\Model\ResourceTemplateReference;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\CompletionProcedure;
use Alcedo\Rml\McpServer\Repository\CompletionProvider;
use Alcedo\Rml\McpServer\Result\CompleteResult;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CompletionProcedureTest extends TestCase
{
    private CompletionProvider&MockObject $completionProvider;

    private CompletionProcedure $procedure;

    protected function setUp(): void
    {
        $this->completionProvider = $this->createMock(CompletionProvider::class);
        $this->procedure = new CompletionProcedure($this->completionProvider);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetProceduresMapExposesComplete(): void
    {
        $server = new Server('test-server', '1.0.0');

        self::assertSame([
            'completion/complete' => [CompletionProcedure::class, 'complete'],
        ], $this->procedure->getProceduresMap($server));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNameAndCapabilities(): void
    {
        self::assertSame('completions', $this->procedure->name());
        self::assertSame([], $this->procedure->capabilities());
    }

    public function testCompleteResolvesAPromptReferenceAndWrapsTheProviderResultInAResult(): void
    {
        $this->completionProvider->expects(self::once())
            ->method('complete')
            ->with(
                self::callback(fn (PromptReference $ref): bool => $ref->name === 'summarize'),
                'style',
                'conc',
                ['language' => 'en']
            )
            ->willReturn(['values' => ['concise', 'conclusive'], 'total' => 2, 'hasMore' => false]);

        $result = $this->procedure->complete(
            ['type' => 'ref/prompt', 'name' => 'summarize'],
            ['name' => 'style', 'value' => 'conc'],
            ['arguments' => ['language' => 'en']]
        );

        self::assertInstanceOf(CompleteResult::class, $result);
        self::assertSame([
            'resultType' => 'complete',
            'completion' => ['values' => ['concise', 'conclusive'], 'total' => 2, 'hasMore' => false],
        ], $result->jsonSerialize());
    }

    public function testCompleteResolvesAResourceTemplateReference(): void
    {
        $this->completionProvider->expects(self::once())
            ->method('complete')
            ->with(
                self::callback(fn (ResourceTemplateReference $ref): bool => $ref->uri === 'file:///{path}'),
                'path',
                '/ho',
                []
            )
            ->willReturn(['values' => ['/home']]);

        $result = $this->procedure->complete(
            ['type' => 'ref/resource', 'uri' => 'file:///{path}'],
            ['name' => 'path', 'value' => '/ho']
        );

        self::assertSame(['/home'], $result->jsonSerialize()['completion']['values']);
    }

    public function testCompleteTruncatesAProviderResultExceedingOneHundredValuesAndFlagsHasMore(): void
    {
        $this->completionProvider->expects(self::once())
            ->method('complete')
            ->willReturn(['values' => array_fill(0, 150, 'value'), 'hasMore' => false]);

        $result = $this->procedure->complete(
            ['type' => 'ref/prompt', 'name' => 'summarize'],
            ['name' => 'style', 'value' => '']
        );

        $completion = $result->jsonSerialize()['completion'];
        self::assertCount(100, $completion['values']);
        self::assertTrue($completion['hasMore']);
    }

    public function testCompleteDefaultsMissingProviderKeysToEmptyValues(): void
    {
        $this->completionProvider->expects(self::once())->method('complete')->willReturn([]);

        $result = $this->procedure->complete(
            ['type' => 'ref/prompt', 'name' => 'summarize'],
            ['name' => 'style', 'value' => '']
        );

        self::assertSame(['values' => []], $result->jsonSerialize()['completion']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCompleteRejectsAnUnrecognizedReferenceType(): void
    {
        try {
            $this->procedure->complete(['type' => 'ref/unknown'], ['name' => 'style', 'value' => '']);
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCompleteWrapsAValidationExceptionFromTheReferenceIntoAnInvalidParamsError(): void
    {
        try {
            $this->procedure->complete(
                ['type' => 'ref/prompt', 'name' => 'not a valid name!'],
                ['name' => 'style', 'value' => '']
            );
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            // This package's own validation of the client's `ref`: its message is shown.
            self::assertArrayHasKey('validation_message', $exception->toError()->data());
        }
    }

    public function testCompleteWrapsAValidationExceptionFromTheProviderWithoutItsMessage(): void
    {
        $this->completionProvider->expects(self::once())
            ->method('complete')
            ->willThrowException(new ValidationException('Invalid URI "http://10.0.3.7/internal"'));
        $logger = new RecordingLogger();
        $procedure = new CompletionProcedure($this->completionProvider, $logger);

        try {
            $procedure->complete(
                ['type' => 'ref/prompt', 'name' => 'summarize'],
                ['name' => 'style', 'value' => '']
            );
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame(['ref' => ['type' => 'ref/prompt', 'name' => 'summarize']], $exception->toError()->data());
        }
        self::assertStringContainsString('10.0.3.7', $logger->records[0][2]['exception']->getMessage());
    }

    public function testCompleteSanitizesAProviderErrorExceptionToItsCode(): void
    {
        $this->completionProvider->expects(self::once())
            ->method('complete')
            ->willThrowException(new ErrorException('quota http://quota.internal', -31029, null, ['retryAfterSeconds' => 5, 'url' => 'x']));

        try {
            $this->procedure->complete(
                ['type' => 'ref/prompt', 'name' => 'summarize'],
                ['name' => 'style', 'value' => '']
            );
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-31029, $exception->getCode());
            self::assertSame('Rate limit exceeded', $exception->getMessage());
            self::assertSame(
                ['ref' => ['type' => 'ref/prompt', 'name' => 'summarize'], 'retryAfterSeconds' => 5],
                $exception->toError()->data()
            );
        }
    }
}
