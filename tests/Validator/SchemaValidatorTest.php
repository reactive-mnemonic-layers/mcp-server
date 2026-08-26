<?php

namespace Alcedo\Rml\McpServer\Tests\Validator;

use Alcedo\Rml\McpServer\Validator\SchemaValidator;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

class SchemaValidatorTest extends TestCase
{
    public function testAllowsEmptyArray(): void
    {
        new SchemaValidator()->validate([]);

        $this->addToAssertionCount(1);
    }

    public function testAllowsObjectSchema(): void
    {
        new SchemaValidator()->validate(['type' => 'object']);

        $this->addToAssertionCount(1);
    }

    public function testRejectsNonArrayValue(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Tool schema must be a JSON Schema object');

        new SchemaValidator()->validate('not-an-array');
    }

    public function testRejectsNonObjectSchema(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Tool schema must be a JSON Schema object');

        new SchemaValidator()->validate(['type' => 'array']);
    }
}
