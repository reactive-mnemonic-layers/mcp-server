<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\NotificationEmitter;
use Alcedo\Rml\McpServer\Exception\DeliberateErrorException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;
use Alcedo\Rml\McpServer\Result\Result;
use Alcedo\Rml\McpServer\Result\SubscriptionsListenResult;

/**
 * MCP procedure group exposing the "subscriptions/listen" JSON-RPC method
 * used by clients to receive change notifications (list changes, resource
 * updates) outside the context of a specific request.
 *
 * The specification models this as a long-lived stream: the server
 * acknowledges the subscription, keeps the stream open, and delivers each
 * opted-in notification as it occurs, ending the stream with a {@see
 * SubscriptionsListenResult} only when it is torn down. This package's
 * transports have no persistent-stream support (see {@see
 * \Alcedo\Rml\McpServer\Contract\NotificationEmitter}), so every call here
 * answers immediately: it acknowledges the request's filter, drains
 * whatever matching notifications a {@see NotificationEmitter} already
 * recorded, and closes. A caller that needs the notification types it
 * requested — just not delivered live — can poll this procedure; a caller
 * that requires true server push needs a transport this package does not
 * provide.
 */
final class SubscriptionsProcedure implements McpProcedure
{
    private int $nextSubscriptionId = 1;

    /**
     * @param NotificationEmitter $emitter The emitter notifications are drained from.
     */
    public function __construct(private readonly NotificationEmitter $emitter)
    {
        // ...
    }

    /**
     * Acknowledges the client's requested notification filter and immediately answers
     * with whatever matching notifications were already recorded.
     *
     * @param array $_meta The request's `_meta` bag.
     * @param array $notifications The requested {@see SubscriptionFilter}, as a wire array.
     *
     * @return Result
     *
     * @throws ErrorException If the filter is invalid.
     */
    public function listen(array $_meta, array $notifications = []): Result
    {
        try {
            $filter = SubscriptionFilter::fromArray($notifications);
        } catch (ValidationException $exception) {
            throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, [
                'validation_message' => $exception->getMessage(),
            ]);
        }
        $pending = [
            Notification::subscriptionsAcknowledged($filter),
            ...$this->emitter->drain($filter),
        ];

        return new SubscriptionsListenResult('complete', $this->nextSubscriptionId++, $pending);
    }

    /**
     * @param Server $server The server the procedures are being registered for.
     *
     * @return array
     */
    public function getProceduresMap(Server $server): array
    {
        return [
            'subscriptions/listen' => [static::class, 'listen'],
        ];
    }
}
