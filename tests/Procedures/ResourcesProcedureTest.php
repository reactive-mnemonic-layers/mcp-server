<?php

namespace Alcedo\Rml\McpServer\Tests\Procedures;

use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest;
use Alcedo\Rml\McpServer\Contract\ProvideCacheHints;
use Alcedo\Rml\McpServer\Contract\ProvideMeta;
use Alcedo\Rml\McpServer\Contract\RequireMeta;
use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\McpServer\Exception\DeliberateErrorException;
use Alcedo\Rml\McpServer\Exception\ResourceNotFoundException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Tests\Fixtures\RecordingLogger;
use Alcedo\Rml\McpServer\Model\MultiRoundTripRequestTrait;
use Alcedo\Rml\McpServer\Model\Resource\TextResourceContents;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Repository\ResourcesContainer;
use Alcedo\Rml\McpServer\Result\InputRequestsResult;
use Alcedo\Rml\McpServer\Result\Resource\ListResourceResult;
use Alcedo\Rml\McpServer\Result\Resource\ListResourceTemplatesResult;
use Alcedo\Rml\McpServer\Result\Resource\ReadResourceResult;
use Alcedo\Rml\McpServer\Result\Resource\Resource;
use Alcedo\Rml\McpServer\Result\Resource\ResourceTemplate;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Utility\Cache;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ResourcesProcedureTest extends TestCase
{
    private ResourcesContainer&MockObject $resourcesContainer;

    protected function setUp(): void
    {
        $this->resourcesContainer = $this->createMock(ResourcesContainer::class);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetProceduresMapExposesListAndRead(): void
    {
        $server = new Server('test-server', '1.0.0');
        $procedure = new ResourcesProcedure($this->resourcesContainer);

        self::assertSame([
            'resources/list' => [ResourcesProcedure::class, 'list'],
            'resources/read' => [ResourcesProcedure::class, 'read'],
            'resources/templates/list' => [ResourcesProcedure::class, 'listTemplates'],
        ], $procedure->getProceduresMap($server));
    }

    public function testListWrapsTheContainerResourcesInAResult(): void
    {
        $resources = [new Resource('file:///notes.txt', 'notes')];
        $this->resourcesContainer->expects(self::once())
            ->method('list')
            ->with('cursor-1')
            ->willReturn($resources);

        $procedure = new ResourcesProcedure($this->resourcesContainer);

        $result = $procedure->list([], 'cursor-1');

        self::assertInstanceOf(ListResourceResult::class, $result);
        self::assertSame([
            'resultType' => 'complete',
            'resources' => $resources,
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->jsonSerialize());
    }

    public function testListDefaultsToAnEmptyCursor(): void
    {
        $this->resourcesContainer->expects(self::once())
            ->method('list')
            ->with('')
            ->willReturn([]);

        $procedure = new ResourcesProcedure($this->resourcesContainer);

        $procedure->list([]);
    }

    public function testListTemplatesWrapsTheContainerResourceTemplatesInAResult(): void
    {
        $templates = [new ResourceTemplate('file:///{path}', 'file')];
        $this->resourcesContainer->expects(self::once())
            ->method('listTemplates')
            ->with('cursor-1')
            ->willReturn($templates);

        $procedure = new ResourcesProcedure($this->resourcesContainer);

        $result = $procedure->listTemplates([], 'cursor-1');

        self::assertInstanceOf(ListResourceTemplatesResult::class, $result);
        self::assertSame([
            'resultType' => 'complete',
            'resourceTemplates' => $templates,
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->jsonSerialize());
    }

    public function testListTemplatesDefaultsToAnEmptyCursor(): void
    {
        $this->resourcesContainer->expects(self::once())
            ->method('listTemplates')
            ->with('')
            ->willReturn([]);

        $procedure = new ResourcesProcedure($this->resourcesContainer);

        $procedure->listTemplates([]);
    }

    public function testListSanitizesAContainerErrorExceptionToItsCode(): void
    {
        $this->resourcesContainer->expects(self::once())
            ->method('list')
            ->willThrowException(new ErrorException('DB at 10.0.3.7 is down', -32000, data: ['dsn' => 'mysql://app:secret@10.0.3.7/mcp']));
        $logger = new RecordingLogger();
        $procedure = new ResourcesProcedure($this->resourcesContainer, $logger);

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
        self::assertSame('Resources container raised a protocol error', $logger->records[0][1]);
        self::assertStringContainsString('10.0.3.7', $logger->records[0][2]['exception']->getMessage());
    }

    public function testListTurnsAContainerValidationExceptionIntoAnInvalidParamsError(): void
    {
        $this->resourcesContainer->expects(self::once())
            ->method('list')
            ->willThrowException(new ValidationException('Cursor 9f2c does not decode: row 18 missing'));
        $logger = new RecordingLogger();
        $procedure = new ResourcesProcedure($this->resourcesContainer, $logger);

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
        self::assertSame('Resources container rejected the request', $logger->records[0][1]);
    }

    public function testListTemplatesSanitizesAContainerErrorExceptionToItsCode(): void
    {
        $this->resourcesContainer->expects(self::once())
            ->method('listTemplates')
            ->willThrowException(new ErrorException('DB at 10.0.3.7 is down', -32000, data: ['dsn' => 'mysql://app:secret@10.0.3.7/mcp']));
        $logger = new RecordingLogger();
        $procedure = new ResourcesProcedure($this->resourcesContainer, $logger);

        try {
            $procedure->listTemplates([], 'cursor-1');
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(-32000, $exception->getCode());
            self::assertSame('Server error', $exception->getMessage());
            self::assertSame(['cursor' => 'cursor-1'], $exception->toError()->data());
        }
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0][0]);
        self::assertSame('Resources container raised a protocol error', $logger->records[0][1]);
        self::assertStringContainsString('10.0.3.7', $logger->records[0][2]['exception']->getMessage());
    }

    public function testListTemplatesTurnsAContainerValidationExceptionIntoAnInvalidParamsError(): void
    {
        $this->resourcesContainer->expects(self::once())
            ->method('listTemplates')
            ->willThrowException(new ValidationException('Cursor 9f2c does not decode: row 18 missing'));
        $logger = new RecordingLogger();
        $procedure = new ResourcesProcedure($this->resourcesContainer, $logger);

        try {
            $procedure->listTemplates([], 'not-a-cursor');
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame('Invalid params', $exception->getMessage());
            self::assertSame(['cursor' => 'not-a-cursor'], $exception->toError()->data());
        }
        self::assertCount(1, $logger->records);
        self::assertSame('info', $logger->records[0][0]);
        self::assertSame('Resources container rejected the request', $logger->records[0][1]);
    }

    public function testListKeepsTheRetryHintsOfARateLimitedContainerAndLogsAtDebug(): void
    {
        $this->resourcesContainer->expects(self::once())
            ->method('list')
            ->willThrowException(new ErrorException(
                'Upstream quota of tenant 42 exhausted',
                -31029,
                data: ['limit' => 10, 'retryAfterSeconds' => 30, 'resetAt' => 1_800_000_000, 'tenant' => 42]
            ));
        $logger = new RecordingLogger();
        $procedure = new ResourcesProcedure($this->resourcesContainer, $logger);

        try {
            $procedure->list([], 'cursor-1');
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(-31029, $exception->getCode());
            self::assertSame('Rate limit exceeded', $exception->getMessage());
            self::assertSame(
                ['cursor' => 'cursor-1', 'limit' => 10, 'retryAfterSeconds' => 30, 'resetAt' => 1_800_000_000],
                $exception->toError()->data()
            );
        }
        self::assertSame('debug', $logger->records[0][0]);
    }

    public function testReadWrapsTheContainerContentsInAResult(): void
    {
        $contents = [new TextResourceContents('file:///notes.txt', 'hello world', 'text/plain')];
        $this->resourcesContainer->expects(self::once())
            ->method('read')
            ->with('file:///notes.txt')
            ->willReturn($contents);

        $procedure = new ResourcesProcedure($this->resourcesContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $result = $procedure->read('file:///notes.txt');

        self::assertInstanceOf(ReadResourceResult::class, $result);
        self::assertSame([
            'resultType' => 'complete',
            '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'test-server', 'version' => '1.0.0']],
            'contents' => $contents,
            'ttlMs' => 0,
            'cacheScope' => 'public',
        ], $result->jsonSerialize());
    }

    public function testReadWrapsAValidationExceptionIntoAnInvalidParamsError(): void
    {
        $this->resourcesContainer->expects(self::once())
            ->method('read')
            ->with('not-a-uri')
            ->willThrowException(new ValidationException('Invalid resource uri'));

        $procedure = new ResourcesProcedure($this->resourcesContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->read('not-a-uri');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadDoesNotExposeAContainerValidationMessageButLogsIt(): void
    {
        $this->resourcesContainer->method('read')
            ->willThrowException(new ValidationException('Invalid URI "http://10.0.3.7/internal/records"'));
        $logger = new RecordingLogger();
        $procedure = new ResourcesProcedure($this->resourcesContainer, $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->read('file:///report');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame(['uri' => 'file:///report'], $exception->toError()->data());
            self::assertStringNotContainsString('10.0.3.7', json_encode($exception->toError()->jsonSerialize(), JSON_UNESCAPED_SLASHES) ?: '');
        }
        self::assertSame('info', $logger->records[0][0]);
        self::assertStringContainsString('10.0.3.7', $logger->records[0][2]['exception']->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadSanitizesAContainerErrorExceptionToItsCode(): void
    {
        $this->resourcesContainer->method('read')
            ->willThrowException(new ErrorException('db-primary.internal refused', -32000, null, ['dsn' => 'mysql://app@db']));
        $procedure = new ResourcesProcedure($this->resourcesContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->read('file:///report');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32000, $exception->getCode());
            self::assertSame('Server error', $exception->getMessage());
            self::assertSame(['uri' => 'file:///report'], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadKeepsTheResourceNotFoundMessageAndLogsARateLimitedDenialAtDebug(): void
    {
        $logger = new RecordingLogger();
        $procedure = new ResourcesProcedure($this->resourcesContainer, $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->resourcesContainer->method('read')->willReturnOnConsecutiveCalls(
            self::throwException(new ErrorException('no such row in db-primary', -32002)),
            self::throwException(new ErrorException('over quota', -31029))
        );

        try {
            $procedure->read('file:///missing');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame('Resource not found', $exception->getMessage());
        }
        try {
            $procedure->read('file:///report');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-31029, $exception->getCode());
        }

        // The missing resource is logged at info (a client can trigger it at will); the
        // RATE_LIMITED denial is expected traffic, logged at debug only.
        self::assertCount(2, $logger->records);
        self::assertSame('info', $logger->records[0][0]);
        self::assertSame('debug', $logger->records[1][0]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadSanitizesADeliberateErrorExceptionThrownByTheContainer(): void
    {
        // Only errors this procedure composes are trusted; one a container constructs
        // (even of the package's internal type) is sanitized like any other.
        $this->resourcesContainer->method('read')->willThrowException(
            DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, null, ['dsn' => 'mysql://app:pw@db'], 'db at 10.0.3.7 down')
        );
        $procedure = new ResourcesProcedure($this->resourcesContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->read('file:///x');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame('Invalid params', $exception->getMessage());
            self::assertSame(['uri' => 'file:///x'], $exception->toError()->data());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadReportsInvalidContentsFromTheContainerAsALoggedInternalError(): void
    {
        $this->resourcesContainer->method('read')->willReturn(['oops']);
        $logger = new RecordingLogger();
        $procedure = new ResourcesProcedure($this->resourcesContainer, $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->read('file:///report');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            // The container's fault, not the client's invalid params.
            self::assertSame(-32603, $exception->getCode());
            self::assertSame(['uri' => 'file:///report'], $exception->toError()->data());
        }
        self::assertSame('error', $logger->records[0][0]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNameAndCapabilities(): void
    {
        $procedure = new ResourcesProcedure($this->resourcesContainer);

        self::assertSame('resources', $procedure->name());
        self::assertSame([], $procedure->capabilities());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadWiresInputResponsesRequestStateAndMetaIntoAMultiRoundTripContainer(): void
    {
        $container = new MultiRoundTripResourcesContainerFixture();
        $container->contents = [new TextResourceContents('file:///notes.txt', 'hello world', 'text/plain')];

        $procedure = new ResourcesProcedure($container);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $result = $procedure->read(
            'file:///notes.txt',
            requestState: 'resume-token',
            inputResponses: ['answer' => 'yes'],
            _meta: ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']
        );

        self::assertInstanceOf(ReadResourceResult::class, $result);
        self::assertSame('resume-token', $container->getRequestState());
        self::assertSame(['answer' => 'yes'], $container->getInputResponses());
        self::assertSame(['io.modelcontextprotocol/protocolVersion' => '2026-07-28'], $container->receivedMeta);
        self::assertSame('contributed-meta-value', $result->jsonSerialize()['_meta']['contributed']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadReturnsAResultFromTheContainerAsIs(): void
    {
        $pausedResult = new InputRequestsResult(['elicit' => ['method' => 'elicitation/create', 'params' => []]], 'request-state');
        $this->resourcesContainer->expects(self::once())
            ->method('read')
            ->with('file:///notes.txt')
            ->willReturn($pausedResult);

        $procedure = new ResourcesProcedure($this->resourcesContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $result = $procedure->read('file:///notes.txt', _meta: [
            'io.modelcontextprotocol/clientCapabilities' => ['elicitation' => []],
        ]);

        self::assertSame($pausedResult, $result);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadStripsAForgedReservedMetaKeyFromTheContainersOwnContribution(): void
    {
        // The com.alcedo-rml/ namespace is reserved package-wide for this package's
        // own _meta extensions (e.g. com.alcedo-rml/rateLimit); a resources
        // container's own contributed meta must never be able to forge an entry
        // under it.
        $container = new ReservedMetaForgingResourcesContainerFixture();
        $container->contents = [new TextResourceContents('file:///notes.txt', 'hello world', 'text/plain')];

        $procedure = new ResourcesProcedure($container);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $result = $procedure->read('file:///notes.txt');

        $meta = $result->jsonSerialize()['_meta'];
        self::assertSame('contributed-meta-value', $meta['contributed']);
        self::assertArrayNotHasKey('com.alcedo-rml/rateLimit', $meta);
    }
    #[AllowMockObjectsWithoutExpectations]
    public function testReadUsesTheCacheHintsOfTheContainer(): void
    {
        $container = new CacheHintsResourcesContainerFixture();
        $container->contents = [new TextResourceContents('file:///notes.txt', 'hello world', 'text/plain')];
        $container->hints = new Cache(60000, 'private');

        $procedure = new ResourcesProcedure($container);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $result = $procedure->read('file:///notes.txt');

        self::assertSame([['resources/read', ['uri' => 'file:///notes.txt']]], $container->hintRequests);
        self::assertSame(60000, $result->jsonSerialize()['ttlMs']);
        self::assertSame('private', $result->jsonSerialize()['cacheScope']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testListUsesTheCacheHintsOfTheContainer(): void
    {
        $container = new CacheHintsResourcesContainerFixture();
        $container->hints = new Cache(30000, 'public');

        $result = (new ResourcesProcedure($container))->list([], 'cursor-1');

        self::assertSame([['resources/list', ['cursor' => 'cursor-1']]], $container->hintRequests);
        self::assertSame(30000, $result->ttlMs());
        self::assertSame('public', $result->cacheScope());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testListTemplatesUsesTheCacheHintsOfTheContainer(): void
    {
        $container = new CacheHintsResourcesContainerFixture();
        $container->hints = new Cache(0, 'private');

        $result = (new ResourcesProcedure($container))->listTemplates([]);

        self::assertSame([['resources/templates/list', ['cursor' => '']]], $container->hintRequests);
        self::assertSame(0, $result->ttlMs());
        self::assertSame('private', $result->cacheScope());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNullCacheHintsFallBackToTheDefaults(): void
    {
        $container = new CacheHintsResourcesContainerFixture();
        $container->contents = [new TextResourceContents('file:///notes.txt', 'hello world', 'text/plain')];

        $procedure = new ResourcesProcedure($container);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        foreach ([$procedure->read('file:///notes.txt'), $procedure->list([]), $procedure->listTemplates([])] as $result) {
            self::assertSame(0, $result->ttlMs());
            self::assertSame('public', $result->cacheScope());
        }
        self::assertCount(3, $container->hintRequests);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadDoesNotAskForCacheHintsWhenTheContainerReturnsItsOwnResult(): void
    {
        $container = new CacheHintsResourcesContainerFixture();
        $own = new ReadResourceResult('complete', [], ttlMs: 5000, cacheScope: 'private');
        $container->readResult = $own;
        $container->hints = new Cache(60000, 'public');

        $procedure = new ResourcesProcedure($container);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        self::assertSame($own, $procedure->read('file:///notes.txt'));
        self::assertSame([], $container->hintRequests);
    }

    public function testReadReportsAResourceNotFoundExceptionWithTheRequestedUri(): void
    {
        $logger = new RecordingLogger();
        $procedure = new ResourcesProcedure($this->resourcesContainer, $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));
        $this->resourcesContainer->expects(self::once())
            ->method('read')
            ->willThrowException(new ResourceNotFoundException('/srv/internal/missing'));

        try {
            $procedure->read('file:///missing');
            self::fail('Expected an ErrorException to be thrown.');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame('Resource not found', $exception->getMessage());
            self::assertSame(['uri' => 'file:///missing'], $exception->toError()->data());
        }
        self::assertSame('info', $logger->records[0][0]);
    }

    public function testReadKeepsTheStandardMessageForOtherInvalidParams(): void
    {
        $this->resourcesContainer->expects(self::once())
            ->method('read')
            ->willThrowException(new ErrorException('bad request state', -32602));
        $procedure = new ResourcesProcedure($this->resourcesContainer);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        $this->expectException(ErrorException::class);
        $this->expectExceptionCode(-32602);
        $this->expectExceptionMessageIs('Invalid params');

        $procedure->read('file:///x');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadDoesNotAskForCacheHintsWhenTheReadFails(): void
    {
        $container = new CacheHintsResourcesContainerFixture();
        $container->readException = new ErrorException('Unknown resource uri', -32002);

        $procedure = new ResourcesProcedure($container);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->read('file:///missing.txt');
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
        }
        self::assertSame([], $container->hintRequests);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInvalidCacheHintsAreReportedAsALoggedInternalError(): void
    {
        $container = new CacheHintsResourcesContainerFixture();
        $container->contents = [new TextResourceContents('file:///notes.txt', 'hello world', 'text/plain')];
        $container->hintsException = new ValidationException('Invalid cache scope: must be "public" or "private"');
        $logger = new RecordingLogger();

        $procedure = new ResourcesProcedure($container, $logger);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->read('file:///notes.txt');
            self::fail('Expected an error');
        } catch (DeliberateErrorException $exception) {
            self::assertSame(-32603, $exception->getCode());
            self::assertSame('Internal error', $exception->getMessage());
            self::assertSame(['uri' => 'file:///notes.txt'], $exception->toError()->data());
        }
        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0][0]);
        self::assertSame('Resource container returned invalid cache hints', $logger->records[0][1]);
        self::assertSame($container->hintsException, $logger->records[0][2]['exception']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testACacheHintsErrorExceptionIsSanitizedToItsCode(): void
    {
        $container = new CacheHintsResourcesContainerFixture();
        $container->hintsException = new ErrorException('Cache store at 10.0.3.7 is down', -32000, data: ['dsn' => 'redis://10.0.3.7']);
        $logger = new RecordingLogger();

        try {
            (new ResourcesProcedure($container, $logger))->list([], 'cursor-1');
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(-32000, $exception->getCode());
            self::assertSame('Server error', $exception->getMessage());
            self::assertSame(['cursor' => 'cursor-1'], $exception->toError()->data());
        }
        self::assertSame('warning', $logger->records[0][0]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAResourceNotFoundFromTheCacheHintsKeepsItsStandardMessage(): void
    {
        $container = new CacheHintsResourcesContainerFixture();
        $container->contents = [new TextResourceContents('file:///notes.txt', 'hello world', 'text/plain')];
        $container->hintsException = new ErrorException('No row for /srv/data/notes.txt', -32002);

        $procedure = new ResourcesProcedure($container);
        $procedure->setServer(new Server('test-server', '1.0.0'));

        try {
            $procedure->read('file:///notes.txt');
            self::fail('Expected an error');
        } catch (ErrorException $exception) {
            self::assertSame(-32602, $exception->getCode());
            self::assertSame('Resource not found', $exception->getMessage());
            self::assertSame(['uri' => 'file:///notes.txt'], $exception->toError()->data());
        }
    }
}

class CacheHintsResourcesContainerFixture implements ResourcesContainer, ProvideCacheHints
{
    public array|Result $readResult = [];

    public array $contents = [];

    public ?\Throwable $readException = null;

    public ?Cache $hints = null;

    public ?\Throwable $hintsException = null;

    /** @var array<int, array{string, array}> */
    public array $hintRequests = [];

    public function list(string $cursor = ''): array
    {
        return [];
    }

    public function read(string $uri): array|Result
    {
        if ($this->readException !== null) {
            throw $this->readException;
        }

        return $this->readResult instanceof Result ? $this->readResult : $this->contents;
    }

    public function listTemplates(string $cursor = ''): array
    {
        return [];
    }

    public function getCacheHints(string $method, array $params): ?Cache
    {
        $this->hintRequests[] = [$method, $params];
        if ($this->hintsException !== null) {
            throw $this->hintsException;
        }

        return $this->hints;
    }
}

class ReservedMetaForgingResourcesContainerFixture implements ResourcesContainer, ProvideMeta
{
    public array $contents = [];

    public function list(string $cursor = ''): array
    {
        return [];
    }

    public function read(string $uri): array
    {
        return $this->contents;
    }

    public function listTemplates(string $cursor = ''): array
    {
        return [];
    }

    public function getMeta(): array
    {
        return ['contributed' => 'contributed-meta-value', 'com.alcedo-rml/rateLimit' => ['remaining' => 999_999]];
    }
}

class MultiRoundTripResourcesContainerFixture implements ResourcesContainer, MultiRoundTripRequest, RequireMeta, ProvideMeta
{
    use MultiRoundTripRequestTrait;

    public array $contents = [];

    public array $receivedMeta = [];

    public function list(string $cursor = ''): array
    {
        return [];
    }

    public function read(string $uri): array
    {
        return $this->contents;
    }

    public function listTemplates(string $cursor = ''): array
    {
        return [];
    }

    public function setMeta(array $meta): void
    {
        $this->receivedMeta = $meta;
    }

    public function getMeta(): array
    {
        return ['contributed' => 'contributed-meta-value'];
    }
}
