<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;

/**
 * Wraps a subschema so that each evaluation counts towards the limits.
 *
 * @internal
 */
final class LimitedSchema implements Schema
{
    /**
     * @param Schema $schema The subschema.
     * @param ValidationLimits $limits The limits of the current validation.
     */
    public function __construct(private readonly Schema $schema, private readonly ValidationLimits $limits)
    {
        // ...
    }

    /**
     * @inheritDoc
     */
    public function validate(ValidationContext $context): ?ValidationError
    {
        $this->limits->enter();
        $error = $this->schema->validate($context);
        $this->limits->leave();

        return $error;
    }

    /**
     * @inheritDoc
     */
    public function info(): SchemaInfo
    {
        return $this->schema->info();
    }
}
