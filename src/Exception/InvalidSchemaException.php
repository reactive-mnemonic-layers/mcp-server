<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Thrown when a JSON Schema itself cannot be used, e.g. because it is written in an
 * unsupported dialect: a mistake in the server's code, whatever value was to be validated.
 */
class InvalidSchemaException extends ValidationException
{
}
