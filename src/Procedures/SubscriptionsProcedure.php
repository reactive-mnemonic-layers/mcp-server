<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\NotificationEmitter;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Exception\DeliberateErrorException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Model\SubscriptionFilter;
use Alcedo\Rml\McpServer\Subscription\Subscription;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * MCP procedure group exposing the "subscriptions/listen" JSON-RPC method used by clients
 * to receive change notifications (list changes, resource updates) outside the context of
 * a specific request.
 *
 * The procedure only sets the subscription up. {@see \Alcedo\Rml\McpServer\McpServer} then
 * opens it under the id of the request and hands it to the transport, which sends its
 * messages for as long as it is open.
 */
final class SubscriptionsProcedure implements McpProcedure, ServerAware
{
    use ServerAwareTrait;
    use SanitizesCalledCodeErrorsTrait;

    /**
     * Every notification a client can ask for, by its name in the request's filter, with
     * the primitive and the capability flag that advertise it.
     */
    private const array CAPABILITIES = [
        'toolsListChanged' => ['tools', 'listChanged'],
        'promptsListChanged' => ['prompts', 'listChanged'],
        'resourcesListChanged' => ['resources', 'listChanged'],
        'resourceSubscriptions' => ['resources', 'subscribe'],
    ];

    /**
     * @param NotificationEmitter $emitter Where the notifications come from.
     * @param string[] $supported The notifications your code emits, by their names in the
     *                            filter. Others are neither advertised nor acknowledged, so
     *                            leave out those you never emit.
     * @param int $pollIntervalMs How often the emitter is asked for new notifications while
     *                            a subscription is open.
     * @param int|null $maxDurationMs After how long the server ends a subscription, or null
     *                                for never. The client can subscribe again.
     * @param LoggerInterface|null $logger Records failures of the emitter.
     *
     * @throws \InvalidArgumentException If a name is unknown or a duration is not positive.
     */
    public function __construct(
        private readonly NotificationEmitter $emitter,
        private readonly array $supported = [
            'toolsListChanged',
            'promptsListChanged',
            'resourcesListChanged',
            'resourceSubscriptions',
        ],
        private readonly int $pollIntervalMs = 500,
        private readonly ?int $maxDurationMs = null,
        private readonly ?LoggerInterface $logger = null
    ) {
        $unknown = array_diff($supported, array_keys(self::CAPABILITIES));
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown notifications: ' . implode(', ', $unknown));
        }
        if ($pollIntervalMs < 1 || ($maxDurationMs !== null && $maxDurationMs < 1)) {
            throw new \InvalidArgumentException('The poll interval and the maximum duration must be positive');
        }
    }

    /**
     * Sets up a subscription to the notifications the client asks for, as far as the
     * server supports them. The acknowledgment tells the client which ones those are.
     *
     * @param array $_meta The request's `_meta` bag.
     * @param array $notifications The requested {@see SubscriptionFilter}, as a wire array.
     *
     * @return Subscription The subscription, not open yet.
     *
     * @throws ErrorException If the filter is invalid, or the emitter fails.
     * @throws \InvalidArgumentException If no server has been associated with this procedure.
     */
    public function listen(array $_meta, array $notifications): Subscription
    {
        if (!$this->server) {
            throw new \InvalidArgumentException('No MCP server found', 404);
        }

        try {
            $requested = SubscriptionFilter::fromArray($notifications);
        } catch (ValidationException $exception) {
            throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, [
                'validation_message' => $exception->getMessage(),
            ]);
        }

        $filter = new SubscriptionFilter(
            $requested->toolsListChanged && $this->isAdvertised('toolsListChanged'),
            $requested->promptsListChanged && $this->isAdvertised('promptsListChanged'),
            $requested->resourcesListChanged && $this->isAdvertised('resourcesListChanged'),
            $this->isAdvertised('resourceSubscriptions') ? $requested->resourceSubscriptions : []
        );

        try {
            $queue = $this->emitter->subscribe($filter);
        } catch (\Throwable $exception) {
            $this->logCalledCodeFailure(LogLevel::ERROR, 'Notification emitter failed', [], $exception);

            throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception);
        }

        return new Subscription(
            $filter,
            $queue,
            $this->pollIntervalMs,
            $this->maxDurationMs,
            $this->server->meta(),
            $this->logger
        );
    }

    /**
     * The capability flags that tell clients which changes of a primitive they can
     * subscribe to.
     *
     * @param string $primitive The primitive's name, e.g. "tools".
     *
     * @return array<string, true> E.g. ["listChanged" => true].
     */
    public function capabilitiesOf(string $primitive): array
    {
        $flags = [];
        foreach ($this->supported as $name) {
            [$owner, $flag] = self::CAPABILITIES[$name];
            if ($owner === $primitive) {
                $flags[$flag] = true;
            }
        }

        return $flags;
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

    /**
     * Tells whether the server advertises a notification. Besides being supported here, it
     * needs its primitive: a server without prompts cannot tell that they changed.
     *
     * @param string $name The notification's name in the filter.
     *
     * @return bool
     */
    private function isAdvertised(string $name): bool
    {
        [$primitive, $flag] = self::CAPABILITIES[$name];
        $capabilities = (array) ($this->server?->capabilities()[$primitive] ?? []);

        return in_array($name, $this->supported, true) && ($capabilities[$flag] ?? false) === true;
    }
}
