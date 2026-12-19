<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Info\DataInfo;
use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;

/**
 * Wraps a subschema so that each evaluation counts towards the limits, and that an array is
 * taken for what the schema expects.
 *
 * @internal
 */
final class LimitedSchema implements Schema
{
    /**
     * @param Schema $schema The subschema.
     * @param ValidationLimits $limits The limits of the current validation.
     * @param ArrayForm $arrayForm Tells lists from objects in the current validation.
     * @param ResultCache $results The results of the current validation.
     */
    public function __construct(
        private readonly Schema $schema,
        private readonly ValidationLimits $limits,
        private readonly ArrayForm $arrayForm,
        private readonly ResultCache $results
    ) {
        // ...
    }

    /**
     * @inheritDoc
     */
    public function validate(ValidationContext $context): ?ValidationError
    {
        $value = $context->currentData();
        $this->limits->enter();
        $this->limits->spend(match (true) {
            // The library splits text that is not plain ASCII into its characters.
            is_string($value) => strlen($value) >> (preg_match('/[\x80-\xFF]/', $value) === 1 ? 6 : 9),
            is_array($value), is_object($value) => count((array) $value) >> 3,
            default => 0,
        });
        $error = (is_array($value) || is_object($value)) && $this->info()->isObject()
            ? $this->validateOnce($context)
            : $this->schema->validate($context);
        $this->limits->leave();

        return $error;
    }

    /**
     * @param ValidationContext $context The context, whose current value is an object or list.
     *
     * @return ValidationError|null
     */
    private function validateOnce(ValidationContext $context): ?ValidationError
    {
        $key = $this->results->key($this, $context, $this->arrayForm->isChosen($context));
        $isValid = $this->results->get($key);
        if ($isValid === true) {
            return null;
        }
        if ($isValid === false) {
            return $this->results->error($key)
                ?? new ValidationError('', $this, DataInfo::fromContext($context), 'Not valid');
        }

        $error = is_array($context->currentData())
            ? $this->arrayForm->validate($this->schema, $context)
            : $this->schema->validate($context);
        $this->results->set($key, $error);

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
