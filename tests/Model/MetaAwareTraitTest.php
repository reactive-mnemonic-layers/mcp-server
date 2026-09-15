<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Model\MetaAwareTrait;
use PHPUnit\Framework\TestCase;

class MetaAwareTraitTest extends TestCase
{
    private function subject(): object
    {
        return new class {
            use MetaAwareTrait;

            public function assignMeta(array $meta): void
            {
                $this->meta = $meta;
            }
        };
    }

    public function testGetMetaDefaultsToAnEmptyArray(): void
    {
        self::assertSame([], $this->subject()->getMeta());
    }

    public function testGetMetaReflectsWhateverTheClassAssignedToItself(): void
    {
        $subject = $this->subject();

        $subject->assignMeta(['foo' => 'bar']);

        self::assertSame(['foo' => 'bar'], $subject->getMeta());
    }
}
