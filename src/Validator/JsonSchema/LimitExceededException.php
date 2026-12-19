<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use RuntimeException;

/**
 * Stops a validation that takes too much work.
 *
 * @internal
 */
final class LimitExceededException extends RuntimeException
{
}
