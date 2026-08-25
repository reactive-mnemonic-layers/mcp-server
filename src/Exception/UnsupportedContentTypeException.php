<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

/**
 * Thrown when the request's Content-Type header is not supported by the
 * transport.
 */
class UnsupportedContentTypeException extends ProcedureException
{
    /**
     * Creates the exception for an unsupported Content-Type.
     *
     * @param string $contentType The Content-Type sent by the client.
     * @param string[] $supportedContentTypes The content types supported by the transport.
     *
     * @return self
     */
    public static function forContentType(string $contentType, array $supportedContentTypes): self
    {
        return new self(
            sprintf(
                'Unsupported Content-Type "%s". Supported: %s.',
                $contentType,
                implode(', ', $supportedContentTypes)
            ),
            ErrorCodes::INVALID_REQUEST->value,
            ['contentType' => $contentType, 'supportedContentTypes' => $supportedContentTypes],
            415
        );
    }
}
