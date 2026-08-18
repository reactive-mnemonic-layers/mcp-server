<?php

namespace Alcedo\Rml\McpServer\Exception;

class ProcedureException extends \Exception
{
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

    public function getHttpCode(): int
    {
        return $this->httpCode;
    }
}
