<?php

namespace Alcedo\Rml\McpServer\Tests\Result\Prompt;

use Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest;
use Alcedo\Rml\McpServer\Contract\ProvideMeta;
use Alcedo\Rml\McpServer\Contract\RequireMeta;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use Alcedo\Rml\McpServer\Result\Prompt\PromptArgument;
use Alcedo\Rml\McpServer\Result\Prompt\PromptMessage;
use Alcedo\Rml\McpServer\Role;
use PHPUnit\Framework\TestCase;

class PromptTest extends TestCase
{
    public function testConstructsWithArguments(): void
    {
        $prompt = new Prompt('summarize', arguments: [new PromptArgument('topic', required: true)]);

        self::assertSame('summarize', $prompt->name);
        self::assertCount(1, $prompt->arguments);
    }

    public function testRejectsInvalidName(): void
    {
        $this->expectException(ValidationException::class);

        new Prompt('has spaces');
    }

    public function testRejectsNonPromptArgumentEntries(): void
    {
        $this->expectException(ValidationException::class);

        /** @phpstan-ignore-next-line */
        new Prompt('summarize', arguments: ['topic']);
    }

    public function testRejectsNonIconEntries(): void
    {
        $this->expectException(ValidationException::class);

        /** @phpstan-ignore-next-line */
        new Prompt('summarize', icons: ['not-an-icon']);
    }

    public function testJsonSerializeReturnsOnlyTheNameWhenNothingElseIsSet(): void
    {
        $prompt = new Prompt('summarize');

        self::assertSame(['name' => 'summarize'], $prompt->jsonSerialize());
    }

    public function testJsonSerializeIncludesSetOptionalFields(): void
    {
        $argument = new PromptArgument('topic', required: true);
        $icon = new Icon('https://example.com/icon.png');

        $prompt = new Prompt(
            'summarize',
            title: 'Summarize',
            description: 'Summarize a topic',
            arguments: [$argument],
            icons: [$icon],
            meta: ['foo' => 'bar']
        );

        self::assertSame([
            'name' => 'summarize',
            'title' => 'Summarize',
            'description' => 'Summarize a topic',
            'arguments' => [$argument],
            'icons' => [$icon],
            '_meta' => ['foo' => 'bar'],
        ], $prompt->jsonSerialize());
    }

    public function testConstructorStripsTheReservedMetaNamespaceFromTheGivenMeta(): void
    {
        // Mirrors the fix applied to McpTool::resolveMeta() for "tools/list": a
        // forged com.alcedo-rml/* entry must not reach a client via "prompts/list"
        // (jsonSerialize(), below) any more than it can via "prompts/get" (which
        // was already safe, through PromptsProcedure's own mergeProvidedMeta()
        // call on getMeta()) -- stripping it once here, at construction, protects
        // both consumers of $this->meta instead of just one.
        $prompt = new Prompt('summarize', meta: [
            'legit' => 'value',
            'com.alcedo-rml/rateLimit' => ['remaining' => 999999, 'limit' => 999999],
        ]);

        self::assertSame(['legit' => 'value'], $prompt->getMeta());
        self::assertSame(['name' => 'summarize', '_meta' => ['legit' => 'value']], $prompt->jsonSerialize());
    }

    public function testBuildPromptMessagesDoesNothingWhenThereAreNoMessages(): void
    {
        $prompt = new Prompt('summarize', arguments: [new PromptArgument('topic', required: true)]);

        $prompt->buildPromptMessages([]);

        self::assertSame([], $prompt->messages);
    }

    public function testBuildPromptMessagesThrowsWhenARequiredArgumentIsMissing(): void
    {
        $prompt = new Prompt(
            'summarize',
            arguments: [new PromptArgument('topic', required: true)],
            messages: [new PromptMessage(Role::User, 'Summarize {topic}')]
        );

        $this->expectException(ValidationException::class);

        $prompt->buildPromptMessages([]);
    }

    public function testBuildPromptMessagesBuildsEachMessage(): void
    {
        $message = new PromptMessage(Role::User, 'Summarize {topic}');
        $prompt = new Prompt(
            'summarize',
            arguments: [new PromptArgument('topic', required: true)],
            messages: [$message]
        );

        $prompt->buildPromptMessages(['topic' => 'cats']);

        self::assertSame([
            'role' => 'user',
            'content' => ['type' => 'text', 'text' => 'Summarize cats'],
        ], json_decode(json_encode($message), true));
    }

    public function testBuildPromptMessagesBuildsMessagesOfEveryRole(): void
    {
        $userMessage = new PromptMessage(Role::User, 'Summarize {topic}');
        $assistantMessage = new PromptMessage(Role::Assistant, 'Sure, I will summarize {topic}.');
        $prompt = new Prompt(
            'summarize',
            arguments: [new PromptArgument('topic', required: true)],
            messages: [$userMessage, $assistantMessage]
        );

        $prompt->buildPromptMessages(['topic' => 'cats']);

        self::assertSame([
            ['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Summarize cats']],
            ['role' => 'assistant', 'content' => ['type' => 'text', 'text' => 'Sure, I will summarize cats.']],
        ], json_decode(json_encode([$userMessage, $assistantMessage]), true));
    }

    public function testImplementsTheMultiRoundTripRequestAndMetaContracts(): void
    {
        $prompt = new Prompt('summarize');

        self::assertInstanceOf(MultiRoundTripRequest::class, $prompt);
        self::assertInstanceOf(ProvideMeta::class, $prompt);
        self::assertInstanceOf(RequireMeta::class, $prompt);
    }

    public function testRequestStateDefaultsToEmptyWhenNeverSet(): void
    {
        $prompt = new Prompt('summarize');

        self::assertSame('', $prompt->getRequestState());
    }

    public function testSetRequestStateIsReturnedByGetRequestState(): void
    {
        $prompt = new Prompt('summarize');

        $prompt->setRequestState('opaque-state-token');

        self::assertSame('opaque-state-token', $prompt->getRequestState());
    }

    public function testInputResponseDefaultsToAnEmptyArrayWhenNeverSet(): void
    {
        $prompt = new Prompt('summarize');

        self::assertSame([], $prompt->getInputResponses());
    }

    public function testSetInputResponsesIsReturnedByGetInputResponses(): void
    {
        $prompt = new Prompt('summarize');

        $prompt->setInputResponses(['github_login' => ['action' => 'accept', 'content' => ['name' => 'octocat']]]);

        self::assertSame(
            ['github_login' => ['action' => 'accept', 'content' => ['name' => 'octocat']]],
            $prompt->getInputResponses()
        );
    }

    public function testGetMetaReturnsTheConstructorMetaWhenSetMetaWasNeverCalled(): void
    {
        $prompt = new Prompt('summarize', meta: ['foo' => 'bar']);

        self::assertSame(['foo' => 'bar'], $prompt->getMeta());
    }

    public function testSetMetaDoesNotAffectTheOwnMetaReturnedByGetMeta(): void
    {
        $prompt = new Prompt('summarize', meta: ['foo' => 'bar']);

        $prompt->setMeta(['traceparent' => '00-abc']);

        self::assertSame(['foo' => 'bar'], $prompt->getMeta());
        self::assertSame(['foo' => 'bar'], $prompt->jsonSerialize()['_meta']);
    }

    public function testSetMetaToAnEmptyArrayDoesNotDiscardTheConstructorMeta(): void
    {
        $prompt = new Prompt('summarize', meta: ['foo' => 'bar']);

        $prompt->setMeta([]);

        self::assertSame(['foo' => 'bar'], $prompt->getMeta());
        self::assertSame(['foo' => 'bar'], $prompt->jsonSerialize()['_meta']);
    }

    public function testRequestMetaDefaultsToAnEmptyArrayWhenNeverSet(): void
    {
        $prompt = new Prompt('summarize');

        self::assertSame([], $prompt->getRequestMeta());
    }

    public function testSetMetaIsExposedViaGetRequestMeta(): void
    {
        $prompt = new Prompt('summarize');

        $prompt->setMeta(['traceparent' => '00-abc']);

        self::assertSame(['traceparent' => '00-abc'], $prompt->getRequestMeta());
    }
}
