<?php

namespace Alcedo\Rml\McpServer\Exception;

use Exception\ProcedureException;

class ProtocolVersionException extends ProcedureException
{
    private const ERROR_CODE = -32022;

    public static function withProtocolVersions(array $supported, string $requested): self
    {
        return new self('Unsupported protocol version', self::ERROR_CODE, [
            'supported' => $supported,
            'request' => $requested,
        ]);
    }
}
