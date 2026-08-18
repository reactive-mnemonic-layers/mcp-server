<?php

namespace Alcedo\Rml\McpServer\Exception;

class UnsupportedProtocolVersionError extends ProcedureException
{
    private const ERROR_CODE = -32022;

    public static function requestedVersionNotSupported(array $supported, string $requested): self
    {
        return new self('Unsupported protocol version', self::ERROR_CODE, [
            'supported' => $supported,
            'requested' => $requested,
        ]);
    }
}
