<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\JsonPointer;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Uri;

/**
 * Finds the parsed form of the schemas inside a schema.
 *
 * @internal
 */
final class Subschemas
{
    /**
     * @param SchemaLoader $loader The loader that knows the whole schema.
     * @param mixed $schema A decoded schema, as found inside the whole one.
     *
     * @return Schema|null Null if it is not an object.
     */
    public static function load(SchemaLoader $loader, mixed $schema): ?Schema
    {
        return is_object($schema) ? $loader->loadObjectSchema($schema) : null;
    }

    /**
     * @param SchemaLoader $loader The loader that knows the whole schema.
     * @param Schema $schema A schema with a "$ref".
     *
     * @return Schema|null The schema it refers to, or null if there is none.
     */
    public static function referenced(SchemaLoader $loader, Schema $schema): ?Schema
    {
        $reference = $schema->info()->data()->{'$ref'} ?? null;
        if (!is_string($reference)) {
            return null;
        }
        $pointer = str_starts_with($reference, '#/') ? JsonPointer::parse(substr($reference, 1)) : null;
        if ($pointer !== null) {
            // Encodes what a URI cannot hold, such as a brace in a name.
            $reference = '#' . $pointer;
        }
        $uri = Uri::merge($reference, $schema->info()->idBaseRoot(), true);

        return $uri === null ? null : $loader->loadSchemaById($uri);
    }
}
