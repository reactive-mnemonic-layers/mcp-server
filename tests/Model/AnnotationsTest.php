<?php

namespace Alcedo\Rml\McpServer\Tests\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Annotations;
use Alcedo\Rml\McpServer\Role;
use PHPUnit\Framework\TestCase;

class AnnotationsTest extends TestCase
{
    public function testJsonSerializeOmitsEmptyFields(): void
    {
        self::assertSame([], (new Annotations())->jsonSerialize());
    }

    public function testJsonSerializeIncludesGivenFields(): void
    {
        $annotations = new Annotations([Role::User, Role::Assistant], 0.5, '2026-08-12T00:00:00Z');

        self::assertSame([
            'audience' => ['user', 'assistant'],
            'priority' => 0.5,
            'lastModified' => '2026-08-12T00:00:00Z',
        ], $annotations->jsonSerialize());
    }

    public function testRejectsNonRoleAudienceEntry(): void
    {
        $this->expectException(ValidationException::class);

        /** @phpstan-ignore-next-line */
        new Annotations(['user']);
    }

    public function testRejectsPriorityAboveOne(): void
    {
        $this->expectException(ValidationException::class);

        new Annotations(priority: 1.1);
    }

    public function testRejectsPriorityBelowZero(): void
    {
        $this->expectException(ValidationException::class);

        new Annotations(priority: -0.1);
    }

    public function testRejectsInvalidLastModified(): void
    {
        $this->expectException(ValidationException::class);

        new Annotations(lastModified: 'not-a-date');
    }
}
