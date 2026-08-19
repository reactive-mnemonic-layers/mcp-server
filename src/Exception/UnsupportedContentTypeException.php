<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

class UnsupportedContentTypeException extends ProcedureException
{
    /**
     * @param string[] $supportedContentTypes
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
