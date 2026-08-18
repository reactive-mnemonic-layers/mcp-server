<?php

namespace Alcedo\Rml\McpServer\Transport\Validation;

use Alcedo\Rml\McpServer\Exception\ProcedureException;
use Psr\Http\Message\RequestInterface;

/**
 * Validates a single precondition an incoming HTTP request must satisfy
 * before it is eligible for JSON-RPC processing.
 */
interface RequestValidatorInterface
{
    /**
     * @throws ProcedureException When the request does not satisfy the precondition.
     */
    public function validate(RequestInterface $request): void;
}
