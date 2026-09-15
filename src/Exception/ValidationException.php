<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Thrown when a value fails validation, e.g. a malformed name, an invalid
 * URI or media type, a non-object JSON Schema, or data that does not
 * satisfy a tool's input/output schema.
 */
class ValidationException extends \Exception
{
    // ...
}
