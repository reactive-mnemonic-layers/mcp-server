<?php

namespace Alcedo\Rml\McpServer\Result;

use Alcedo\Rml\McpServer\Model\Server;

/**
 * The result of a "server/discover" call, wrapping the negotiated
 * {@see Server} so its properties and `_meta` are serialized into the
 * JSON-RPC response.
 */
readonly class ServerResult extends Result
{
    /**
     * Constructor method.
     *
     * @param string $resultType The result's type discriminator.
     * @param Server $server The server to expose in the result.
     */
    public function __construct(string $resultType, private Server $server)
    {
        parent::__construct($resultType, $this->server->meta());
    }

    /**
     * @return array The wrapped server's properties.
     */
    public function properties(): array
    {
        return $this->server->properties();
    }
}
