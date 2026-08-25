<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

/**
 * Thrown when a required HTTP header is missing from the request.
 */
class MissingHeaderException extends ProcedureException
{
    /**
     * Creates the exception for a missing header.
     *
     * @param string $header The name of the missing header.
     *
     * @return self
     */
    public static function forHeader(string $header): self
    {
        return new self(
            sprintf('The "%s" header is required.', $header),
            ErrorCodes::INVALID_REQUEST->value,
            ['header' => $header],
            400
        );
    }
}
