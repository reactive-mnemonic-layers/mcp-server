<?php

namespace Alcedo\Rml\McpServer\Tests\Validator;

use Alcedo\Rml\McpServer\Validator\NameValidator;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

class NameValidatorTest extends TestCase
{
    public function testAllowsValidName(): void
    {
        new NameValidator()->validate('search-tool_1');

        $this->addToAssertionCount(1);
    }

    public function testRejectsNameWithSpaces(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid name');

        new NameValidator()->validate('has spaces');
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid name');

        new NameValidator()->validate('');
    }

    public function testUsesTheGivenLabelInTheExceptionMessage(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Invalid tool name');

        new NameValidator()->validate('has spaces', 'tool name');
    }
}
