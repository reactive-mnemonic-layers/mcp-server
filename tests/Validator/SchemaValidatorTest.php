<?php

namespace Alcedo\Rml\McpServer\Tests\Validator;

use Alcedo\Rml\McpServer\Model\Content\ImageContent;
use Alcedo\Rml\McpServer\Model\Content\TextContent;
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

    public function testValidateSchemaAllowsEmptySchema(): void
    {
        new SchemaValidator()->validateSchema(['anything' => 'goes'], []);

        $this->addToAssertionCount(1);
    }

    public function testValidateSchemaAllowsValidArguments(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1],
                'age' => ['type' => 'integer', 'minimum' => 0],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['name'],
        ];

        new SchemaValidator()->validateSchema(['name' => 'Ada', 'age' => 30, 'tags' => ['a', 'b']], $schema);

        $this->addToAssertionCount(1);
    }

    public function testValidateSchemaRejectsMissingRequiredProperty(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Missing required property "name"');

        $schema = [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
            'required' => ['name'],
        ];

        new SchemaValidator()->validateSchema([], $schema);
    }

    public function testValidateSchemaRejectsWrongPropertyType(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Value at "age" must be of type "integer"');

        $schema = [
            'type' => 'object',
            'properties' => ['age' => ['type' => 'integer']],
        ];

        new SchemaValidator()->validateSchema(['age' => 'not-a-number'], $schema);
    }

    public function testValidateSchemaRejectsUnknownEnumValue(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Value at "color" must be one of the allowed values');

        $schema = [
            'type' => 'object',
            'properties' => ['color' => ['type' => 'string', 'enum' => ['red', 'green', 'blue']]],
        ];

        new SchemaValidator()->validateSchema(['color' => 'purple'], $schema);
    }

    public function testValidateSchemaRejectsAdditionalPropertiesWhenDisallowed(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Unexpected property "extra"');

        $schema = [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
            'additionalProperties' => false,
        ];

        new SchemaValidator()->validateSchema(['name' => 'Ada', 'extra' => 'nope'], $schema);
    }

    public function testValidateSchemaRejectsInvalidArrayItem(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Value at "tags.1" must be of type "string"');

        $schema = [
            'type' => 'object',
            'properties' => ['tags' => ['type' => 'array', 'items' => ['type' => 'string']]],
        ];

        new SchemaValidator()->validateSchema(['tags' => ['ok', 42]], $schema);
    }

    public function testValidateSchemaValidatesNestedObjects(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Missing required property "address.city"');

        $schema = [
            'type' => 'object',
            'properties' => [
                'address' => [
                    'type' => 'object',
                    'properties' => ['city' => ['type' => 'string']],
                    'required' => ['city'],
                ],
            ],
            'required' => ['address'],
        ];

        new SchemaValidator()->validateSchema(['address' => []], $schema);
    }

    public function testValidateSchemaAcceptsContentBlockWithStructuredText(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'temperature' => ['type' => 'number'],
                'unit' => ['type' => 'string', 'enum' => ['C', 'F']],
            ],
            'required' => ['temperature', 'unit'],
        ];

        new SchemaValidator()->validateSchema(
            new TextContent(json_encode(['temperature' => 21.5, 'unit' => 'C'])),
            $schema
        );

        $this->addToAssertionCount(1);
    }

    public function testValidateSchemaRejectsContentBlockThatViolatesSchema(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Value at "unit" must be one of the allowed values');

        $schema = [
            'type' => 'object',
            'properties' => [
                'temperature' => ['type' => 'number'],
                'unit' => ['type' => 'string', 'enum' => ['C', 'F']],
            ],
        ];

        new SchemaValidator()->validateSchema(
            new TextContent(json_encode(['temperature' => 21.5, 'unit' => 'K'])),
            $schema
        );
    }

    public function testValidateSchemaValidatesNonTextContentBlockParameters(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'data' => ['type' => 'string', 'minLength' => 1],
                'mimeType' => ['type' => 'string', 'pattern' => '^image/'],
            ],
            'required' => ['data', 'mimeType'],
        ];

        new SchemaValidator()->validateSchema(
            new ImageContent(base64_encode('binary'), 'image/png'),
            $schema
        );

        $this->addToAssertionCount(1);
    }

    public function testValidateSchemaRejectsNonTextContentBlockThatViolatesSchema(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('String at "mimeType" does not match the required pattern');

        $schema = [
            'type' => 'object',
            'properties' => ['mimeType' => ['type' => 'string', 'pattern' => '^audio/']],
        ];

        new SchemaValidator()->validateSchema(
            new ImageContent(base64_encode('binary'), 'image/png'),
            $schema
        );
    }
}
