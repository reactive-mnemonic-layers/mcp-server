<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\PromptReference;
use PHPUnit\Framework\TestCase;

class PromptReferenceTest extends TestCase
{
    public function testConstructorRejectsAnInvalidName(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid prompt name');

        new PromptReference('not a valid name!');
    }

    public function testFromArrayBuildsAReferenceFromTheWireRepresentation(): void
    {
        $reference = PromptReference::fromArray(['name' => 'summarize', 'title' => 'Summarize']);

        self::assertSame('summarize', $reference->name);
        self::assertSame('Summarize', $reference->title);
    }

    public function testFromArrayDefaultsTitleToNull(): void
    {
        $reference = PromptReference::fromArray(['name' => 'summarize']);

        self::assertNull($reference->title);
    }

    public function testFromArrayRejectsAMissingName(): void
    {
        $this->expectException(ValidationException::class);

        PromptReference::fromArray([]);
    }

    public function testJsonSerializeOmitsTitleWhenUnset(): void
    {
        $reference = new PromptReference('summarize');

        self::assertSame(['type' => 'ref/prompt', 'name' => 'summarize'], $reference->jsonSerialize());
    }

    public function testJsonSerializeIncludesTitleWhenSet(): void
    {
        $reference = new PromptReference('summarize', 'Summarize');

        self::assertSame(
            ['type' => 'ref/prompt', 'name' => 'summarize', 'title' => 'Summarize'],
            $reference->jsonSerialize()
        );
    }
}
