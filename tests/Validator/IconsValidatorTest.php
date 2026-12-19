<?php

namespace Alcedo\Rml\McpServer\Tests\Validator;

use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Validator\IconsValidator;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

class IconsValidatorTest extends TestCase
{
    public function testAllowsEmptyArray(): void
    {
        new IconsValidator()->validate([]);

        $this->addToAssertionCount(1);
    }

    public function testAllowsArrayOfIcons(): void
    {
        new IconsValidator()->validate([new Icon('https://example.com/icon.png')]);

        $this->addToAssertionCount(1);
    }

    public function testRejectsNonArrayValue(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Icons property must be array');

        new IconsValidator()->validate('not-an-array');
    }

    public function testRejectsNonIconEntries(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Every icon must be an instance of ' . Icon::class);

        new IconsValidator()->validate(['not-an-icon']);
    }
}
