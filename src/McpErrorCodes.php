<?php

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

enum McpErrorCodes: int
{
    case UNSUPPORTED_PROTOCOL = -32022;
}
