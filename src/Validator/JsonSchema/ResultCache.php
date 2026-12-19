<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;

/**
 * Remembers which schemas an object or list satisfied. Some are asked again, when a list is
 * tried as an object or to find unevaluated properties. Without this, the work would double
 * with every level of a nested value.
 *
 * @internal
 */
final class ResultCache
{
    /**
     * How many errors are kept. They take much more memory than the fact that there was one.
     */
    private const int MAX_ERRORS = 1000;

    /**
     * @var array<string, bool> Whether the value satisfied the schema.
     */
    private array $results = [];

    /**
     * @var array<string, ValidationError> Why it did not, for the first ones.
     */
    private array $errors = [];

    /**
     * @param ValidationLimits $limits The limits of the current validation.
     */
    public function __construct(private readonly ValidationLimits $limits)
    {
        // ...
    }

    /**
     * @param Schema $schema The schema.
     * @param ValidationContext $context The context, with the value.
     * @param bool $isChosen Whether it was decided before that the value is the list it looks like.
     *
     * @return string The key to remember the result by.
     */
    public function key(Schema $schema, ValidationContext $context, bool $isChosen): string
    {
        $form = match (true) {
            is_object($context->currentData()) => 'o',
            $isChosen => 'l',
            default => '?',
        };
        $key = spl_object_id($schema->info()->data()) . $form;
        foreach ($context->fullDataPath() as $segment) {
            // With the length, as a name can have any character that would separate them.
            $key .= strlen((string) $segment) . ':' . $segment;
        }

        // Names can be as long as the client likes, and each value inside repeats them.
        $this->limits->spend(strlen($key) >> 6);

        return strlen($key) > 64 ? hash('sha256', $key, true) : $key;
    }

    /**
     * @param string $key The key.
     *
     * @return bool|null Whether the value satisfied the schema, or null if it was not asked yet.
     */
    public function get(string $key): ?bool
    {
        return $this->results[$key] ?? null;
    }

    /**
     * @param string $key The key.
     *
     * @return ValidationError|null Why the value did not satisfy the schema, if that was kept.
     */
    public function error(string $key): ?ValidationError
    {
        return $this->errors[$key] ?? null;
    }

    /**
     * @param string $key The key.
     * @param ValidationError|null $error Why the value did not satisfy the schema, or null if it did.
     *
     * @return void
     */
    public function set(string $key, ?ValidationError $error): void
    {
        $this->results[$key] = $error === null;
        if ($error !== null && count($this->errors) < self::MAX_ERRORS) {
            $this->errors[$key] = $error;
        }
    }
}
