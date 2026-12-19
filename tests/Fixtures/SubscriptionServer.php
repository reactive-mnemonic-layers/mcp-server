<?php

namespace Alcedo\Rml\McpServer\Tests\Fixtures;

use Alcedo\Rml\JsonRpc\Factory\RequestFactory;
use Alcedo\Rml\McpServer\Contract\NotificationEmitter;
use Alcedo\Rml\McpServer\McpProtocol;
use Alcedo\Rml\McpServer\McpServer;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Alcedo\Rml\McpServer\Repository\ToolsContainer;
use Psr\Container\ContainerInterface;

/**
 * Builds a server with subscriptions and one tool, "touch", which emits a
 * "notifications/tools/list_changed".
 */
final class SubscriptionServer
{
    public static function create(NotificationEmitter $emitter, ?int $maxDurationMs = null): McpServer
    {
        $tools = new class ($emitter) implements ToolsContainer {
            public function __construct(private readonly NotificationEmitter $emitter)
            {
            }

            public function list(string $cursor): array
            {
                return [];
            }

            public function has(string $id): bool
            {
                return $id === 'touch';
            }

            public function get(string $id): callable
            {
                return function (): string {
                    $this->emitter->emit(Notification::toolsListChanged());

                    return 'touched';
                };
            }
        };
        $services = [
            ServerProcedure::class => new ServerProcedure(),
            ToolsProcedure::class => new ToolsProcedure($tools),
            SubscriptionsProcedure::class => new SubscriptionsProcedure(
                $emitter,
                pollIntervalMs: 10,
                maxDurationMs: $maxDurationMs
            ),
        ];
        $container = new class ($services) implements ContainerInterface {
            public function __construct(private readonly array $services)
            {
            }

            public function get(string $id): object
            {
                return $this->services[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        };

        return new McpServer(new McpProtocol(
            $services[ServerProcedure::class],
            $services[ToolsProcedure::class],
            null,
            null,
            $container,
            $services[SubscriptionsProcedure::class]
        ), new RequestFactory());
    }
}
