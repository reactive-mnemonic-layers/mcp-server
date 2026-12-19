<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Exception\ProcedureException;
use Alcedo\Rml\McpServer\Subscription\Subscription;

/**
 * A transport that can keep sending messages for a request after it was handled, which
 * "subscriptions/listen" needs. Separate from {@see Transport}, so that a transport that
 * only answers requests stays valid: there, the method does not exist for the client and
 * no change notifications are advertised.
 */
interface StreamingTransport extends Transport
{
    /**
     * Takes over an open subscription: sends what {@see Subscription::next()} returns, in
     * that order, until it has ended. The method must not block until then; it only
     * arranges for the messages to be sent.
     *
     * @param Subscription $subscription The subscription, already opened.
     *
     * @return void
     *
     * @throws ProcedureException If this client cannot receive a stream. The request is
     *                            then answered with this error.
     */
    public function stream(Subscription $subscription): void;

    /**
     * Ends a subscription at the client's request. Nothing more may be sent for it. An
     * unknown id is ignored, since the subscription may have just ended by itself.
     *
     * @param int|string $requestId The id of the "subscriptions/listen" request.
     *
     * @return void
     */
    public function cancel(int|string $requestId): void;
}
