<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Exception\MissingPromptArgumentException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Tests\Fixtures\InputRequestingPromptFixture;
use Alcedo\Rml\McpServer\Tests\Fixtures\RecordingLogger;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Result\InputRequestsResult;
use Alcedo\Rml\McpServer\Result\Prompt\GetPromptResult;
use Alcedo\Rml\McpServer\Result\Prompt\ListPromptsResult;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use Alcedo\Rml\McpServer\Result\Prompt\PromptArgument;
use Alcedo\Rml\McpServer\Result\Prompt\PromptMessage;
use Alcedo\Rml\McpServer\Role;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PromptsProcedureTest extends TestCase
{
    private PromptsContainer&MockObject $promptsContainer;

    protected function setUp(): void
    {
        $this->promptsContainer = $this->createMock(PromptsContainer::class);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetProceduresMapExposesList(): void
    {
        $server = new Server('test-server', '1.0.0');
        $procedure = new PromptsProcedure($this->promptsContainer);

        self::assertSame([
            'prompts/list' => [PromptsProcedure::class, 'list'],
            'prompts/get' => [PromptsProcedure::class, 'get'],
        ], $procedure->getProceduresMap($server));
    }

    public function testListWrapsTheContainerPromptsInAResult(): void
    {
        $prompts = [new Prompt('summarize')];
        $this->promptsContainer->expects(self::once())
            ->method('list')
            ->with('cursor-1')
            ->willReturn($prompts);

        $procedure = new PromptsProcedure($this->promptsContainer);

        $result = $procedure->list([], 'cursor-1');

        self::assertInstanceOf(ListPromptsResult::class, $result);
        self::assertSame([
            'resultType' => 'complete',
            'prompts' => $prompts,
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->jsonSerialize());
    }

    public function testListDefaultsToAnEmptyCursor(): void
    {
        $this->promptsContainer->expects(self::once())
            ->method('list')
            ->with('')
            ->willReturn([]);

        $procedure = new PromptsProcedure($this->promptsContainer);

        $procedure->list([]);
    }

    public function testListSanitizesAContainerErrorExceptionToItsCode(): void
    {
        $this->promptsContainer->expects(self::once())
            ->method('list')
            ->willThrowException(new ErrorException('DB at 10.0.3.7 is down', -32000, data: ['dsn' => 'mysql://app:secret@10.0.3.7/mcp']));
        $logger = new RecordingLogger();
        $procedure = new PromptsProcedure($this->promptsContainer, $logger);

        try {
            $procedure->list([], 'cursor-1');
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(-32000, $exception->getCode());
            self::assertSame('Server error', $exception->getMessage());
            self::assertSame(['cursor' => 'cursor-1'], $exception->toError()->data());
        }
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0][0]);
        self::assertSame('Prompts container raised a protocol error', $logger->records[0][1]);
        self::assertStringContainsString('10.0.3.7', $logger->records[0][2]['exception']->getMessage());
    }

    public function testListTurnsAContainerValidationExceptionIntoAnInvalidParamsError(): void
    {
        $this->promptsContainer->expects(self::once())
            ->method('list')
            ->willThrowException(new ValidationException('Cursor 9f2c does not decode: row 18 missing'));
        $logger = new RecordingLogger();
        $procedure = new PromptsProcedure($this->promptsContainer, $logger);

        try {
            $procedure->list([], 'not-a-cursor');
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame('Invalid params', $exception->getMessage());
            self::assertSame(['cursor' => 'not-a-cursor'], $exception->toError()->data());
        }
        self::assertCount(1, $logger->records);
        self::assertSame('info', $logger->records[0][0]);
        self::assertSame('Prompts container rejected the request', $logger->records[0][1]);
    }

    public function testGetBuildsThePromptMessagesAndReturnsAGetPromptResult(): void
    {
        $message = new PromptMessage(Role::User, 'Summarize {topic}');
        $prompt = new Prompt('summarize', description: 'A summary prompt', messages: [$message]);
        $this->promptsContainer->expects(self::once())
            ->method('get')
            ->with('summarize')
            ->willReturn($prompt);

        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $result = $procedure->get('summarize', ['topic' => 'cats']);

        self::assertInstanceOf(GetPromptResult::class, $result);
        self::assertSame([
            'resultType' => 'complete',
            '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'test-server', 'version' => '1.0.0']],
            'messages' => [$message],
            'description' => 'A summary prompt',
        ], $result->jsonSerialize());
        self::assertSame([
            'role' => 'user',
            'content' => ['type' => 'text', 'text' => 'Summarize cats'],
        ], json_decode(json_encode($message), true));
    }

    public function testGetStripsAForgedReservedMetaKeyFromThePromptsOwnContribution(): void
    {
        // The com.alcedo-rml/ namespace is reserved package-wide for this package's
        // own _meta extensions (e.g. com.alcedo-rml/rateLimit); a prompt's own
        // contributed meta must never be able to forge an entry under it.
        $message = new PromptMessage(Role::User, 'Summarize {topic}');
        $prompt = new Prompt(
            'summarize',
            messages: [$message],
            meta: ['custom' => 'meta-value', 'com.alcedo-rml/rateLimit' => ['remaining' => 999_999]]
        );
        $this->promptsContainer->expects(self::once())->method('get')->with('summarize')->willReturn($prompt);

        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $result = $procedure->get('summarize');

        $meta = $result->jsonSerialize()['_meta'];
        self::assertSame('meta-value', $meta['custom']);
        self::assertArrayNotHasKey('com.alcedo-rml/rateLimit', $meta);
    }

    public function testGetWrapsAMissingRequiredArgumentIntoAnInvalidParamsError(): void
    {
        $message = new PromptMessage(Role::User, 'Summarize {topic}');
        $prompt = new Prompt(
            'summarize',
            arguments: [new PromptArgument('topic', required: true)],
            messages: [$message]
        );
        $this->promptsContainer->expects(self::once())->method('get')->with('summarize')->willReturn($prompt);

        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->get('summarize');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            // This package's own check of the client's arguments: its message is shown.
            self::assertSame('Argument "topic" is required.', $exception->toError()->data()['validation_message']);
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetHonorsAPromptThatSuppliesADefaultForARequiredArgument(): void
    {
        $prompt = new DefaultingPromptFixture(
            'summarize',
            arguments: [new PromptArgument('tone', required: true)],
            messages: [new PromptMessage(Role::User, 'Summarize in a {tone} tone')]
        );
        $this->promptsContainer->method('get')->willReturn($prompt);
        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        self::assertInstanceOf(GetPromptResult::class, $procedure->get('summarize'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetShowsTheMissingArgumentOfAPromptThatBuildsItsMessagesLazily(): void
    {
        $prompt = new LazyMessagesPromptFixture('summarize', arguments: [new PromptArgument('topic', required: true)]);
        $this->promptsContainer->method('get')->willReturn($prompt);
        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->get('summarize');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame('Argument "topic" is required.', $exception->toError()->data()['validation_message']);
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetDoesNotRequireArgumentsOfAPromptWithNoMessagesYet(): void
    {
        // E.g. a multi-round-trip prompt whose messages come in a later round.
        $prompt = new Prompt('summarize', arguments: [new PromptArgument('topic', required: true)]);
        $this->promptsContainer->method('get')->willReturn($prompt);
        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        self::assertInstanceOf(GetPromptResult::class, $procedure->get('summarize'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetWithholdsAMissingArgumentExceptionForAnUndeclaredArgument(): void
    {
        // Thrown by the container, naming something the prompt never declared: not
        // the prompt's own check, so nothing of it reaches the client.
        $this->promptsContainer->method('get')
            ->willThrowException(MissingPromptArgumentException::forArgument('mysql://app:pw@10.0.3.7'));
        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->get('summarize');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame(['prompt' => 'summarize'], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetWithholdsAMissingArgumentExceptionForAnArgumentTheClientSent(): void
    {
        $prompt = new StateRecheckingPromptFixture(
            'summarize',
            arguments: [new PromptArgument('topic', required: true)],
            messages: [new PromptMessage(Role::User, 'Summarize {topic}')]
        );
        $this->promptsContainer->method('get')->willReturn($prompt);
        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->get('summarize', ['topic' => 'x']);
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(['prompt' => 'summarize'], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetDoesNotExposeAContainerValidationMessageButLogsIt(): void
    {
        $this->promptsContainer->method('get')
            ->willThrowException(new ValidationException('Invalid URI "http://10.0.3.7/internal"'));
        $logger = new RecordingLogger();
        $procedure = new PromptsProcedure($this->promptsContainer, $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->get('summarize');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame(['prompt' => 'summarize'], $exception->toError()->data());
        }
        self::assertStringContainsString('10.0.3.7', $logger->records[0][2]['exception']->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetSanitizesAContainerErrorExceptionToItsCode(): void
    {
        $this->promptsContainer->method('get')
            ->willThrowException(new ErrorException('upstream http://billing.internal down', -32601, null, ['url' => 'x']));
        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->get('summarize');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32601, $exception->getCode());
            self::assertSame('Method not found', $exception->getMessage());
            self::assertSame(['prompt' => 'summarize'], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetReportsAnUnknownPromptAsInvalidParamsWhenTheContainerReturnsNull(): void
    {
        $this->promptsContainer->method('get')->willReturn(null);
        $logger = new RecordingLogger();
        $procedure = new PromptsProcedure($this->promptsContainer, $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->get('missing');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame('Invalid params', $exception->getMessage());
            self::assertSame([
                'prompt' => 'missing',
                'validation_message' => 'Unknown prompt "missing".',
            ], $exception->toError()->data());
        }
        self::assertSame('info', $logger->records[0][0]);
        self::assertSame('Prompt not found', $logger->records[0][1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetReportsAnUnknownPromptWhenTheContainerReturnsSomethingElse(): void
    {
        $this->promptsContainer->method('get')->willReturn(['name' => 'summarize']);
        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $this->expectException(ErrorException::class);
        $this->expectExceptionCode(-32602);

        $procedure->get('summarize');
    }

    public function testGetWiresInputResponseAndRequestStateIntoThePrompt(): void
    {
        $prompt = new Prompt('summarize', messages: [new PromptMessage(Role::User, 'hi')]);
        $this->promptsContainer->expects(self::once())->method('get')->with('summarize')->willReturn($prompt);

        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $procedure->get('summarize', [], 'previous-state', ['answer' => 'yes']);

        self::assertSame(['answer' => 'yes'], $prompt->getInputResponses());
        self::assertSame('previous-state', $prompt->getRequestState());
    }

    public function testGetMergesTheServerMetaWithThePromptsOwnDeclaredMeta(): void
    {
        $prompt = new Prompt(
            'summarize',
            meta: ['com.example/generatedAt' => '2026-09-15'],
            messages: [new PromptMessage(Role::User, 'hi')]
        );
        $this->promptsContainer->expects(self::once())->method('get')->with('summarize')->willReturn($prompt);

        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $result = $procedure->get('summarize');

        self::assertSame([
            'io.modelcontextprotocol/serverInfo' => ['name' => 'test-server', 'version' => '1.0.0'],
            'com.example/generatedAt' => '2026-09-15',
        ], $result->meta());
    }

    public function testGetPassesTheRequestMetaToThePromptWithoutAffectingItsOwnDeclaredMeta(): void
    {
        $prompt = new Prompt(
            'summarize',
            meta: ['com.example/generatedAt' => '2026-09-15'],
            messages: [new PromptMessage(Role::User, 'hi')]
        );
        $this->promptsContainer->expects(self::once())->method('get')->with('summarize')->willReturn($prompt);

        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $result = $procedure->get('summarize', [], '', [], ['traceparent' => 'abc']);

        self::assertSame(['traceparent' => 'abc'], $prompt->getRequestMeta());
        self::assertSame([
            'io.modelcontextprotocol/serverInfo' => ['name' => 'test-server', 'version' => '1.0.0'],
            'com.example/generatedAt' => '2026-09-15',
        ], $result->meta());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetReturnsTheInputThePromptAsksForAndThenItsMessages(): void
    {
        $seen = [];
        $prompt = new InputRequestingPromptFixture(
            'summarize',
            static function (array $arguments, Prompt $prompt) use (&$seen): ?InputRequestsResult {
                $seen[] = [$arguments, $prompt->getRequestState(), $prompt->getInputResponses()];

                return $prompt->getInputResponses() === []
                    ? new InputRequestsResult(['a' => ['method' => 'roots/list']], 'round-1')
                    : null;
            },
            messages: [new PromptMessage(Role::User, 'Summarize {topic}')]
        );
        $this->promptsContainer->method('get')->willReturn($prompt);
        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $meta = ['io.modelcontextprotocol/clientCapabilities' => ['roots' => []]];

        $first = $procedure->get('summarize', ['topic' => 'cats'], _meta: $meta);
        $second = $procedure->get('summarize', ['topic' => 'cats'], 'round-1', ['a' => ['roots' => []]], $meta);

        self::assertSame([
            'resultType' => 'input_required',
            'inputRequests' => ['a' => ['method' => 'roots/list']],
            'requestState' => 'round-1',
        ], $first->jsonSerialize());
        self::assertInstanceOf(GetPromptResult::class, $second);
        self::assertStringContainsString('Summarize cats', json_encode($second));
        self::assertSame([
            [['topic' => 'cats'], '', []],
            [['topic' => 'cats'], 'round-1', ['a' => ['roots' => []]]],
        ], $seen);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAPromptCanAskForAMissingRequiredArgument(): void
    {
        $inputRequests = new InputRequestsResult([], 'ask-topic');
        $prompt = new InputRequestingPromptFixture(
            'summarize',
            static fn (array $arguments): ?InputRequestsResult => $arguments === [] ? $inputRequests : null,
            [new PromptArgument('topic', required: true)],
            [new PromptMessage(Role::User, 'Summarize {topic}')]
        );
        $this->promptsContainer->method('get')->willReturn($prompt);
        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        self::assertSame($inputRequests, $procedure->get('summarize'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetSanitizesAnErrorOfThePromptsInputRequests(): void
    {
        $prompt = new InputRequestingPromptFixture(
            'summarize',
            static fn () => throw new ErrorException('db at 10.0.3.7 down', -32000, data: ['dsn' => '10.0.3.7'])
        );
        $this->promptsContainer->method('get')->willReturn($prompt);
        $procedure = new PromptsProcedure($this->promptsContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->get('summarize');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32000, $exception->getCode());
            self::assertSame('Server error', $exception->getMessage());
            self::assertSame(['prompt' => 'summarize'], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNameAndCapabilities(): void
    {
        $procedure = new PromptsProcedure($this->promptsContainer);

        self::assertSame('prompts', $procedure->name());
        self::assertSame([], $procedure->capabilities());
    }
}

class DefaultingPromptFixture extends Prompt
{
    public function buildPromptMessages(array $arguments, ?\Alcedo\Rml\McpServer\Model\Annotations $annotations = null): void
    {
        parent::buildPromptMessages($arguments + ['tone' => 'neutral'], $annotations);
    }
}

class LazyMessagesPromptFixture extends Prompt
{
    public function buildPromptMessages(array $arguments, ?\Alcedo\Rml\McpServer\Model\Annotations $annotations = null): void
    {
        $this->messages = [new PromptMessage(Role::User, 'Summarize {topic}')];
        parent::buildPromptMessages($arguments, $annotations);
    }
}

class StateRecheckingPromptFixture extends Prompt
{
    public function setRequestState(string $requestState): void
    {
        throw MissingPromptArgumentException::forArgument('topic');
    }
}
