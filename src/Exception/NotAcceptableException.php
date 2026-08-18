<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

class NotAcceptableException extends ProcedureException
{
    /**
     * @param string[] $supportedMediaTypes
     */
    public static function forAcceptHeader(string $acceptHeader, array $supportedMediaTypes): self
    {
        return new self(
            sprintf(
                'None of the requested media types "%s" are supported. Supported: %s.',
                $acceptHeader,
                implode(', ', $supportedMediaTypes)
            ),
            ErrorCodes::INVALID_REQUEST->value,
            ['accept' => $acceptHeader, 'supportedMediaTypes' => $supportedMediaTypes],
            406
        );
    }
}
