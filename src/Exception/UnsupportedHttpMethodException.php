<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

/**
 * Thrown when the request's HTTP method is not allowed by the transport.
 */
class UnsupportedHttpMethodException extends ProcedureException
{
    /**
     * Creates the exception for a disallowed HTTP method.
     *
     * @param string $method The HTTP method sent by the client.
     * @param string[] $allowedMethods The methods allowed by the transport.
     *
     * @return self
     */
    public static function forMethod(string $method, array $allowedMethods): self
    {
        return new self(
            sprintf(
                'HTTP method "%s" is not allowed. Allowed methods: %s.',
                $method,
                implode(', ', $allowedMethods)
            ),
            ErrorCodes::INVALID_REQUEST->value,
            ['method' => $method, 'allowedMethods' => $allowedMethods],
            405
        );
    }
}
