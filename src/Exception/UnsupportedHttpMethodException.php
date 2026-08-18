<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

class UnsupportedHttpMethodException extends ProcedureException
{
    /**
     * @param string[] $allowedMethods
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
