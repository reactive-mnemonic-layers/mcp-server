<?php

namespace Alcedo\Rml\McpServer\Exception;

class ProcedureException extends \Exception
{
    public function __construct(string $message, int $code = 0, private readonly array $data = [])
    {
        parent::__construct($message, $code);
    }

    /**
     * @return array
     */
    public function getData(): array
    {
        return $this->data;
    }
}
