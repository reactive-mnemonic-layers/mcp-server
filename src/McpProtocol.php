<?php

namespace Alcedo\Rml\McpServer;

use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\JsonRpc\ProceduresCollection;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Contract\ProgressTransport;
use Alcedo\Rml\McpServer\Contract\ToolCallValidator;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Procedures\CompletionProcedure;
use Alcedo\Rml\McpServer\Procedures\PromptsProcedure;
use Alcedo\Rml\McpServer\Procedures\ResourcesProcedure;
use Alcedo\Rml\McpServer\Procedures\ServerProcedure;
use Alcedo\Rml\McpServer\Procedures\SubscriptionsProcedure;
use Alcedo\Rml\McpServer\Procedures\ToolsProcedure;
use Psr\Container\ContainerInterface;

/**
 * The container of JSON-RPC procedures exposed by the MCP server, assembled
 * from the individual MCP procedure groups (server, tools, prompts,
 * resources) for the currently active server.
 */
final class McpProtocol extends ProceduresCollection implements ServerAware
{
    use ServerAwareTrait;

    /**
     * The MCP protocol version implemented by this package, always added to
     * the set of versions a server supports.
     */
    public const string MCP_VERSION = '2026-07-28';

    /**
     * @var bool Whether the current transport can carry subscriptions.
     */
    private bool $streaming = true;

    /**
     * Constructor method.
     *
     * @param ServerProcedure|null $serverProcedure The server discovery procedure group, if any.
     * @param ToolsProcedure|null $toolsProcedure The tools procedure group, if any.
     * @param PromptsProcedure|null $promptsProcedure The prompts procedure group, if any.
     * @param ResourcesProcedure|null $resourceProcedure The resources procedure group, if any.
     * @param ContainerInterface $provider A container used to resolve the underlying services.
     * @param SubscriptionsProcedure|null $subscriptionsProcedure The subscriptions procedure group, if any.
     * @param CompletionProcedure|null $completionProcedure The completion procedure group, if any.
     */
    public function __construct(
        private readonly ?ServerProcedure $serverProcedure,
        private readonly ?ToolsProcedure $toolsProcedure,
        private readonly ?PromptsProcedure $promptsProcedure,
        private readonly ?ResourcesProcedure $resourceProcedure,
        ContainerInterface $provider,
        private readonly ?SubscriptionsProcedure $subscriptionsProcedure = null,
        private readonly ?CompletionProcedure $completionProcedure = null
    ) {
        parent::__construct($provider, []);
    }

    /**
     * Loads the procedure maps of every configured procedure group for the
     * given server. A no-op when already initialized for the same server and the
     * same kind of transport.
     *
     * @param Server $server The server the procedures are being registered for.
     * @param bool $streaming Whether the transport can carry subscriptions. If not,
     *                        "subscriptions/listen" does not exist and no change
     *                        notifications are advertised.
     *
     * @return void
     */
    public function init(Server $server, bool $streaming = true): void
    {
        // Also for a server already initialized: a long-running worker may build an equal
        // Server object for every request, and each is checked for the versions it supports.
        $server->addSupportedVersion(self::MCP_VERSION);

        try {
            $this->assertServerIsSame($server);
            if ($streaming === $this->streaming) {
                return;
            }
        } catch (\InvalidArgumentException) {
            // Another server: load everything for it.
        }

        $this->setServer($server);
        $this->streaming = $streaming;
        $subscriptions = $streaming ? $this->subscriptionsProcedure : null;
        $this->loadProcedureMap($this->serverProcedure);
        $this->loadProcedureMap($this->toolsProcedure, $subscriptions);
        $this->loadProcedureMap($this->promptsProcedure, $subscriptions);
        $this->loadProcedureMap($this->resourceProcedure, $subscriptions);
        $this->loadProcedureMap($subscriptions);
        $this->loadProcedureMap($this->completionProcedure);
    }

    /**
     * Sets what checks "tools/call" requests against the tool's input schema.
     *
     * @param ToolCallValidator|null $validator The current transport if it needs to, or null.
     *
     * @return void
     */
    public function setToolCallValidator(?ToolCallValidator $validator): void
    {
        $this->toolsProcedure?->setToolCallValidator($validator);
    }

    /**
     * Sets what sends the progress that tools report.
     *
     * @param ProgressTransport|null $transport The current transport if it can, or null.
     *
     * @return void
     */
    public function setProgressTransport(?ProgressTransport $transport): void
    {
        $this->toolsProcedure?->setProgressTransport($transport);
    }

    /**
     * Tells whether a method exists. "subscriptions/listen" does not for a transport that
     * cannot carry subscriptions, even if it was registered for another one before.
     *
     * @param string $id The JSON-RPC method.
     *
     * @return bool
     */
    public function has(string $id): bool
    {
        return parent::has($id) && ($this->streaming || $id !== 'subscriptions/listen');
    }

    /**
     * Registers every procedure exposed by the given procedure group, if any.
     * A no-op when $procedure is null, so a server that only configures a
     * subset of the procedure groups (e.g. tools only, no prompts or
     * resources) can still be built.
     *
     * @param McpProcedure|null $procedure The procedure group to load, or null to skip.
     * @param SubscriptionsProcedure|null $subscriptions Adds the capability flags of the
     *                                                   changes clients can subscribe to.
     *
     * @return void
     *
     * @throws \RuntimeException If no server has been set yet.
     */
    private function loadProcedureMap(?McpProcedure $procedure, ?SubscriptionsProcedure $subscriptions = null): void
    {
        if ($procedure === null) {
            return;
        }

        if (!$this->getServer()) {
            throw new \RuntimeException('Server not found');
        }

        if ($procedure instanceof ServerAware) {
            $procedure->setServer($this->server);
        }

        if ($procedure instanceof McpPrimitive) {
            $this->server->addCapability($procedure->name(), (object) (
                $procedure->capabilities() + ($subscriptions?->capabilitiesOf($procedure->name()) ?? [])
            ));
        }

        foreach ($procedure->getProceduresMap($this->getServer()) as $name => $procedure) {
            $this->add($name, $procedure);
        }
    }
}
