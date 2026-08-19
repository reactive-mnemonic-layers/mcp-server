<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

class MissingHeaderException extends ProcedureException
{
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
