<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Result\InputRequestsResult;

/**
 * Interface for a {@see \Alcedo\Rml\McpServer\Result\Prompt\Prompt} that may ask the client for
 * input before its messages are built, as part of an MCP multi-round-trip exchange. A tool or
 * resources container does not need it: it returns the {@see InputRequestsResult} itself.
 */
interface ProvideInputRequests
{
    /**
     * Called for every "prompts/get" request, after the prompt received the request state, the
     * input responses and `_meta`, and before its messages are built. A required argument may
     * still be missing here, so that a prompt can ask for it.
     *
     * @param array $arguments The arguments the client sent, not checked yet.
     *
     * @return InputRequestsResult|null What to ask the client for, or null to build the messages.
     */
    public function getInputRequests(array $arguments): ?InputRequestsResult;
}
