<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

/**
 * Thrown when none of the media types requested via the Accept header are
 * supported by the transport.
 */
class NotAcceptableException extends ProcedureException
{
    /**
     * Creates the exception for an unsupported Accept header.
     *
     * @param string $acceptHeader The Accept header value sent by the client.
     * @param string[] $supportedMediaTypes The media types supported by the transport.
     *
     * @return self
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
