<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;

/**
 * Thrown by a resources container when the requested resource does not exist. The client
 * gets "Invalid params" with the message "Resource not found", as the MCP specification
 * requires. The code alone does not tell this apart from other invalid params, hence the
 * separate exception.
 */
class ResourceNotFoundException extends ErrorException
{
    /**
     * Constructor method.
     *
     * @param string $uri The uri of the resource that does not exist.
     * @param \Throwable|null $previous The underlying failure, kept server-side only.
     */
    public function __construct(string $uri, ?\Throwable $previous = null)
    {
        parent::__construct('Resource not found', ErrorCodes::INVALID_PARAMS->value, $previous, ['uri' => $uri]);
    }
}
