<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Base exception for errors raised while processing an MCP procedure, e.g.
 * request validation failures. Carries additional error context and the
 * HTTP status code that should be reported back to the client.
 */
class ProcedureException extends \Exception
{
    /**
     * Constructor method.
     *
     * @param string $message The exception message.
     * @param int $code The JSON-RPC error code.
     * @param array $data Additional context describing the error.
     * @param int $httpCode The HTTP status code that should be returned to the client.
     */
    public function __construct(
        string $message,
        int $code = 0,
        protected array $data = [],
        protected int $httpCode = 200
    ) {
        parent::__construct($message, $code);
    }

    /**
     * @return array
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * @return int
     */
    public function getHttpCode(): int
    {
        return $this->httpCode;
    }
}
