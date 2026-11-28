<?php

namespace Alcedo\Rml\McpServer\Tests\Attribute;

use Alcedo\Rml\McpServer\Attribute\McpTool;
use Alcedo\Rml\McpServer\Contract\AnnotationsAwareClass;
use Alcedo\Rml\McpServer\Contract\IconsAwareClass;
use Alcedo\Rml\McpServer\Contract\MetaAwareClass;
use Alcedo\Rml\McpServer\Contract\SchemaAwareClass;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Contract\Annotations as AnnotationsContract;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Result\Tool\ToolAnnotations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ToolTest extends TestCase
{
    public function testDefaults(): void
    {
        $tool = new McpTool('search');

        self::assertSame('search', $tool->name);
        self::assertNull($tool->title);
        self::assertNull($tool->description);
        self::assertSame([], $tool->inputSchema);
        self::assertNull($tool->outputSchema);
        self::assertNull($tool->annotations);
        self::assertSame([], $tool->icons);
        self::assertSame([], $tool->meta);
        self::assertSame('__invoke', $tool->method);
    }

    public function testConstructorAssignsAllProperties(): void
    {
        $annotations = new ToolAnnotations('Search');
        $icon = new Icon('https://example.com/icon.png');

        $tool = new McpTool(
            name: 'search',
            title: 'Search',
            description: 'Searches things',
            inputSchema: ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]],
            outputSchema: ['type' => 'array'],
            annotations: $annotations,
            icons: [$icon],
            meta: ['foo' => 'bar'],
            method: 'search'
        );

        self::assertSame('search', $tool->name);
        self::assertSame('Search', $tool->title);
        self::assertSame('Searches things', $tool->description);
        self::assertSame(['type' => 'object', 'properties' => ['q' => ['type' => 'string']]], $tool->inputSchema);
        self::assertSame(['type' => 'array'], $tool->outputSchema);
        self::assertSame($annotations, $tool->annotations);
        self::assertSame([$icon], $tool->icons);
        self::assertSame(['foo' => 'bar'], $tool->meta);
        self::assertSame('search', $tool->method);
    }

    public function testRejectsInvalidName(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid tool name');

        new McpTool('has spaces');
    }

    public function testRejectsInputSchemaWithWrongRootType(): void
    {
        $this->expectException(ValidationException::class);

        new McpTool('search', inputSchema: ['type' => 'string']);
    }

    public function testRejectsNonIconEntries(): void
    {
        $this->expectException(ValidationException::class);

        /** @phpstan-ignore-next-line */
        new McpTool('search', icons: ['not-an-icon']);
    }

    public function testConstructorStripsTheReservedMetaNamespaceRegardlessOfHowItIsBuilt(): void
    {
        // fromClass() (see the test below) is not the only way a descriptor reaches
        // this constructor: a ToolsContainer implementation building one directly,
        // from its own source (a DB row, a config file -- not a MetaAwareClass), is
        // just as untrusted a source of _meta as a tool class's own getMeta() is, and
        // had no protection at all before this constructor filtered unconditionally.
        $tool = new McpTool('search', meta: [
            'legit' => 'value',
            'com.alcedo-rml/rateLimit' => ['remaining' => 999999, 'limit' => 999999],
        ]);

        self::assertSame(['legit' => 'value'], $tool->meta);
    }

    public function testToArray(): void
    {
        $tool = new McpTool('search', 'Search', 'Searches things', method: 'search');

        self::assertSame([
            'name' => 'search',
            'title' => 'Search',
            'description' => 'Searches things',
            'inputSchema' => ['type' => 'object'],
            'outputSchema' => null,
            'annotations' => null,
            'icons' => [],
            'meta' => [],
            'method' => 'search',
        ], $tool->toArray());
    }

    public function testJsonSerializeWithMinimalDataDefaultsInputSchema(): void
    {
        $tool = new McpTool('search');

        self::assertSame([
            'name' => 'search',
            'inputSchema' => ['type' => 'object'],
        ], $tool->jsonSerialize());
    }

    public function testJsonSerializeIncludesAllSetFields(): void
    {
        $annotations = new ToolAnnotations('Search');
        $icon = new Icon('https://example.com/icon.png');

        $tool = new McpTool(
            name: 'search',
            title: 'Search',
            description: 'Searches things',
            inputSchema: ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]],
            outputSchema: ['type' => 'array'],
            annotations: $annotations,
            icons: [$icon],
            meta: ['foo' => 'bar']
        );

        self::assertSame([
            'name' => 'search',
            'title' => 'Search',
            'description' => 'Searches things',
            'inputSchema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]],
            'outputSchema' => ['type' => 'array'],
            'annotations' => $annotations,
            'icons' => [$icon],
            '_meta' => ['foo' => 'bar'],
        ], $tool->jsonSerialize());
    }

    public function testReadableViaReflectionOnDecoratedClass(): void
    {
        $reflection = new ReflectionClass(ToolFixture::class);
        $attribute = $reflection->getAttributes(McpTool::class)[0]->newInstance();

        self::assertInstanceOf(McpTool::class, $attribute);
        self::assertSame('search', $attribute->name);
        self::assertSame('Search', $attribute->title);
        self::assertSame('search', $attribute->method);
    }

    public function testIsRepeatableOnClass(): void
    {
        $reflection = new ReflectionClass(ToolFixture::class);
        $attributes = $reflection->getAttributes(McpTool::class);

        self::assertCount(2, $attributes);
        self::assertSame('search', $attributes[0]->newInstance()->name);
        self::assertSame('search-more', $attributes[1]->newInstance()->name);
    }

    public function testFromClassDerivesEveryAwareContractFromTheImplementationClass(): void
    {
        $tool = McpTool::fromClass(AwareToolFixture::class, 'search', 'Search', 'Searches things', 'search');

        self::assertSame('search', $tool->name);
        self::assertSame('Search', $tool->title);
        self::assertSame('Searches things', $tool->description);
        self::assertSame(AwareToolFixture::INPUT_SCHEMA, $tool->inputSchema);
        self::assertSame(AwareToolFixture::OUTPUT_SCHEMA, $tool->outputSchema);
        self::assertEquals(new ToolAnnotations('Search'), $tool->annotations);
        self::assertEquals([new Icon('https://example.com/icon.png')], $tool->icons);
        self::assertSame(['source' => 'fixture'], $tool->meta);
        self::assertSame('search', $tool->method);
    }

    public function testFromClassFallsBackToDefaultsWhenClassImplementsNoAwareContract(): void
    {
        $tool = McpTool::fromClass(PlainToolFixture::class, 'search');

        self::assertSame([], $tool->inputSchema);
        self::assertNull($tool->outputSchema);
        self::assertNull($tool->annotations);
        self::assertSame([], $tool->icons);
        self::assertSame([], $tool->meta);
    }

    public function testFromClassStripsTheReservedMetaNamespaceFromTheClassSOwnContribution(): void
    {
        // A tool class's own getMeta() is just as untrusted a source as the _meta it
        // contributes at call time -- every other _meta-exposing path in this package
        // (a "tools/call" result, a prompt's "prompts/get" result, a resources
        // container's "resources/read" result) already strips this namespace from a
        // tool/prompt/resources contribution before exposing it; this descriptor,
        // built once from the class via fromClass(), must not be the one path left
        // forgeable merely by moving the forged key into a static method instead.
        $tool = McpTool::fromClass(ForgedMetaToolFixture::class, 'search');

        self::assertSame(['legit' => 'value'], $tool->meta);
    }

    public function testFromClassTreatsAnEmptyOutputSchemaAsAbsent(): void
    {
        $tool = McpTool::fromClass(SchemaAwareWithEmptyOutputFixture::class, 'search');

        self::assertNull($tool->outputSchema);
    }

    public function testFromClassIgnoresAnnotationsOfTheWrongConcreteType(): void
    {
        $tool = McpTool::fromClass(WrongAnnotationsTypeFixture::class, 'search');

        self::assertNull($tool->annotations);
    }
}

#[McpTool(name: 'search', title: 'Search', method: 'search')]
#[McpTool(name: 'search-more', method: 'searchMore')]
class ToolFixture
{
    public function search(): void
    {
    }

    public function searchMore(): void
    {
    }
}

class PlainToolFixture
{
}

class AwareToolFixture implements SchemaAwareClass, AnnotationsAwareClass, IconsAwareClass, MetaAwareClass
{
    public const INPUT_SCHEMA = ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]];

    public const OUTPUT_SCHEMA = ['type' => 'array'];

    public static function getInputSchema(): array
    {
        return self::INPUT_SCHEMA;
    }

    public static function getOutputSchema(): array
    {
        return self::OUTPUT_SCHEMA;
    }

    public static function getAnnotations(): ToolAnnotations
    {
        return new ToolAnnotations('Search');
    }

    public static function getIcons(): array
    {
        return [new Icon('https://example.com/icon.png')];
    }

    public static function getMeta(): array
    {
        return ['source' => 'fixture'];
    }
}

/**
 * A minimal, non-ToolAnnotations implementer of the generic Contract\Annotations
 * marker interface, used to prove that resolveToolAnnotations() discards an
 * annotations instance of the wrong concrete type rather than assigning it.
 */
class OtherAnnotationsFixture implements AnnotationsContract
{
    public function toArray(): array
    {
        return [];
    }
}

class WrongAnnotationsTypeFixture implements AnnotationsAwareClass
{
    public static function getAnnotations(): AnnotationsContract
    {
        return new OtherAnnotationsFixture();
    }
}

class SchemaAwareWithEmptyOutputFixture implements SchemaAwareClass
{
    public static function getInputSchema(): array
    {
        return [];
    }

    public static function getOutputSchema(): array
    {
        return [];
    }
}

class ForgedMetaToolFixture implements MetaAwareClass
{
    public static function getMeta(): array
    {
        return [
            'legit' => 'value',
            'com.alcedo-rml/rateLimit' => ['remaining' => 999999, 'limit' => 999999],
        ];
    }
}
