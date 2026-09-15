<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Contract\ProvideMeta;
use Alcedo\Rml\McpServer\Contract\RequireMeta;
use Alcedo\Rml\McpServer\Model\MetaAwareTrait;
use Alcedo\Rml\McpServer\Model\RequestMetaAwareTrait;
use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for a class that implements both {@see ProvideMeta} and
 * {@see RequireMeta}: receiving the request's `_meta` via {@see RequireMeta::setMeta()}
 * must never overwrite what the class itself contributes via {@see ProvideMeta::getMeta()}.
 */
class ProvideAndRequireMetaDoNotCollideTest extends TestCase
{
    private function subject(array $ownMeta = []): object
    {
        return new class ($ownMeta) implements ProvideMeta, RequireMeta {
            use MetaAwareTrait;
            use RequestMetaAwareTrait;

            public function __construct(array $meta)
            {
                $this->meta = $meta;
            }
        };
    }

    public function testReceivingRequestMetaDoesNotChangeTheContributedMeta(): void
    {
        $subject = $this->subject(['com.example/contributed' => 'value']);

        $subject->setMeta(['traceparent' => '00-abc']);

        self::assertSame(['com.example/contributed' => 'value'], $subject->getMeta());
        self::assertSame(['traceparent' => '00-abc'], $subject->getRequestMeta());
    }

    public function testReceivingAnEmptyRequestMetaDoesNotDiscardTheContributedMeta(): void
    {
        $subject = $this->subject(['com.example/contributed' => 'value']);

        $subject->setMeta([]);

        self::assertSame(['com.example/contributed' => 'value'], $subject->getMeta());
        self::assertSame([], $subject->getRequestMeta());
    }
}
