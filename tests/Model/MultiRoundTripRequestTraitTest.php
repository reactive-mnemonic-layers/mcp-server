<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Model\MultiRoundTripRequestTrait;
use PHPUnit\Framework\TestCase;

class MultiRoundTripRequestTraitTest extends TestCase
{
    private function subject(): object
    {
        return new class {
            use MultiRoundTripRequestTrait;
        };
    }

    public function testGetInputResponseDefaultsToAnEmptyArray(): void
    {
        self::assertSame([], $this->subject()->getInputResponses());
    }

    public function testSetInputResponsesIsReturnedByGetInputResponses(): void
    {
        $subject = $this->subject();

        $subject->setInputResponses(['github_login' => ['action' => 'accept']]);

        self::assertSame(['github_login' => ['action' => 'accept']], $subject->getInputResponses());
    }

    public function testSetRequestStateIsReturnedByGetRequestState(): void
    {
        $subject = $this->subject();

        $subject->setRequestState('opaque-token');

        self::assertSame('opaque-token', $subject->getRequestState());
    }
}
