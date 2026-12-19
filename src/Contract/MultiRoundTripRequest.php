<?php

namespace Alcedo\Rml\McpServer\Contract;

/**
 * Interface for a tool that may pause execution to request further input
 * from the client and resume once that input is provided, as part of an
 * MCP multi-round-trip ("elicitation") exchange.
 */
interface MultiRoundTripRequest
{
    /**
     * Provides the client's answers to a previous round of input requests.
     *
     * @param array $inputResponses The responses keyed by the requested input names.
     *
     * @return void
     */
    public function setInputResponses(array $inputResponses): void;

    /**
     * Provides the opaque request state carried across round trips so the
     * tool can resume where it left off.
     *
     * @param string $requestState The state token returned with the previous input request.
     *
     * @return void
     */
    public function setRequestState(string $requestState): void;
}
