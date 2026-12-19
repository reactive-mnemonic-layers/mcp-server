<?php

namespace Alcedo\Rml\McpServer\Exception;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;

/**
 * Thrown by a transport when a message is valid JSON but not a valid JSON-RPC
 * request, e.g. a bare number, or an object whose `params` is a string. Reported as
 * "Invalid Request" under the id of the message, when it has a usable one.
 */
class InvalidRequestException extends ProcedureException
{
    /**
     * @var int|string|null The id of the rejected message, or null if it has none that
     *                      can be used in a response.
     */
    private int|string|null $requestId = null;

    /**
     * Creates the exception for a rejected message.
     *
     * @param string $reason What is wrong with the message; sent to the client.
     * @param int|string|null $requestId The id of the message, if it has a usable one.
     *
     * @return self
     */
    public static function create(string $reason, int|string|null $requestId = null): self
    {
        $exception = new self(
            ErrorCodes::INVALID_REQUEST->message(),
            ErrorCodes::INVALID_REQUEST->value,
            ['reason' => $reason],
            400
        );
        $exception->requestId = $requestId;

        return $exception;
    }

    /**
     * @return int|string|null The id of the rejected message, or null if it has none that
     *                         can be used in a response.
     */
    public function requestId(): int|string|null
    {
        return $this->requestId;
    }
}
