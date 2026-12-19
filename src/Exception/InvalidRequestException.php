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
     * @var bool Whether the rejected message is a notification, which must not be answered.
     */
    private bool $notification = false;

    /**
     * Creates the exception for a rejected message.
     *
     * @param string $reason What is wrong with the message; sent to the client.
     * @param int|string|null $requestId The id of the message, if it has a usable one.
     * @param bool $notification Whether the message is a notification.
     *
     * @return self
     */
    public static function create(string $reason, int|string|null $requestId = null, bool $notification = false): self
    {
        $exception = new self(
            ErrorCodes::INVALID_REQUEST->message(),
            ErrorCodes::INVALID_REQUEST->value,
            ['reason' => $reason],
            400
        );
        $exception->requestId = $requestId;
        $exception->notification = $notification;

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

    /**
     * @return bool Whether the rejected message is a notification, which must not be answered.
     */
    public function isNotification(): bool
    {
        return $this->notification;
    }
}
