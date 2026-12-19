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

    public function testValidateSchemaAcceptsAValueMatchingAnyOfAListOfAlternativeTypes(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['id' => ['type' => ['string', 'integer']]],
        ];

        new SchemaValidator()->validateSchema(['id' => 'abc'], $schema);
        new SchemaValidator()->validateSchema(['id' => 42], $schema);

        $this->addToAssertionCount(2);
    }

    public function testValidateSchemaRejectsAValueMatchingNoneOfAListOfAlternativeTypes(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Value at "id" must be of type "string|integer"');

        $schema = [
            'type' => 'object',
            'properties' => ['id' => ['type' => ['string', 'integer']]],
        ];

        new SchemaValidator()->validateSchema(['id' => true], $schema);
    }

    public function testValidateSchemaSkipsValidationForTypesWithNoSpecificRules(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['active' => ['type' => 'boolean']],
        ];

        new SchemaValidator()->validateSchema(['active' => true], $schema);

        $this->addToAssertionCount(1);
    }

    public function testValidateSchemaRejectsArrayExceedingMaxItems(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Array at "tags" must contain at most 2 item(s)');

        $schema = [
            'type' => 'object',
            'properties' => ['tags' => ['type' => 'array', 'maxItems' => 2]],
        ];

        new SchemaValidator()->validateSchema(['tags' => ['a', 'b', 'c']], $schema);
    }

    public function testValidateSchemaRejectsStringExceedingMaxLength(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('String at "name" must be at most 3 character(s) long');

        $schema = [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string', 'maxLength' => 3]],
        ];

        new SchemaValidator()->validateSchema(['name' => 'Ada Lovelace'], $schema);
    }

    public function testValidateSchemaRejectsNumberExceedingMaximum(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Number at "age" must be less than or equal to 120');

        $schema = [
            'type' => 'object',
            'properties' => ['age' => ['type' => 'integer', 'maximum' => 120]],
        ];

        new SchemaValidator()->validateSchema(['age' => 200], $schema);
    }

    public function testValidateSchemaRejectsNumberBelowMinimum(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Number at "age" must be greater than or equal to 0');

        $schema = [
            'type' => 'object',
            'properties' => ['age' => ['type' => 'integer', 'minimum' => 0]],
        ];

        new SchemaValidator()->validateSchema(['age' => -1], $schema);
    }

    public function testValidateSchemaRejectsStringBelowMinLength(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('String at "name" must be at least 3 character(s) long');

        $schema = [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string', 'minLength' => 3]],
        ];

        new SchemaValidator()->validateSchema(['name' => 'Al'], $schema);
    }

    public function testValidateSchemaRejectsArrayBelowMinItems(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageIs('Array at "tags" must contain at least 2 item(s)');

        $schema = [
            'type' => 'object',
            'properties' => ['tags' => ['type' => 'array', 'minItems' => 2]],
        ];

        new SchemaValidator()->validateSchema(['tags' => ['a']], $schema);
    }

    public function testValidateSchemaAcceptsANullValueForTheNullType(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['middleName' => ['type' => 'null']],
        ];

        new SchemaValidator()->validateSchema(['middleName' => null], $schema);

        $this->addToAssertionCount(1);
    }
}
