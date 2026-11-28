<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\McpErrorCodes;
use Throwable;

/**
 * A protocol error this package raises DELIBERATELY while handling a request,
 * with a code, message and data it composed itself -- as opposed to an
 * {@see ErrorException} that merely surfaced from code this package calls (a
 * tool, its hooks, a container, a dependency), whose message and data may carry
 * internal details and are therefore never passed to the client as-is.
 *
 * @internal
 */
final class DeliberateErrorException extends ErrorException
{
    /**
     * @param ErrorCodes|McpErrorCodes $code The error code; its standard message is used
     *                                       unless $message is given.
     * @param Throwable|null $previous The underlying failure, kept server-side only.
     * @param array $data The client-visible error data.
     * @param string|null $message A message composed by this package, if not the standard one.
     *
     * @return self
     */
    public static function of(
        ErrorCodes|McpErrorCodes $code,
        ?Throwable $previous = null,
        array $data = [],
        ?string $message = null
    ): self {
        return new self(
            $message ?? ($code instanceof ErrorCodes ? $code->message() : 'Request failed'),
            $code->value,
            $previous,
            $data
        );
    }
}
