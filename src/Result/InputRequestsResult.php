<?php

namespace Alcedo\Rml\McpServer\Result;

use Alcedo\Rml\McpServer\Exception\InvalidInputRequestsException;

/**
 * The result returned when a tool, prompt or resources container pauses execution
 * to ask the client for more input, carrying the pending input requests and the
 * opaque request state needed to resume, as part of an MCP multi-round-trip exchange.
 */
readonly class InputRequestsResult extends Result
{
    /**
     * Constructor method.
     *
     * @param array $inputRequests The input requests to send back to the client. Empty to only
     *                             have the request repeated with the state.
     * @param string $requestState The opaque state token to be returned with the client's
     *                             response. Empty for none.
     *
     * @throws InvalidInputRequestsException If both are empty: MCP requires at least one of them.
     */
    public function __construct(
        private array $inputRequests,
        private string $requestState
    ) {
        if ($this->inputRequests === [] && $this->requestState === '') {
            throw new InvalidInputRequestsException('An input_required result needs input requests or a request state');
        }

        parent::__construct('input_required', []);
    }

    /**
     * @return array The input requests and the request state, as an "inputRequests"/"requestState" pair.
     */
    public function properties(): array
    {
        $properties = [];
        if ($this->inputRequests) {
            // A list would be sent as a JSON array, but MCP has an object here. The client then
            // answers under the keys "0", "1" and so on.
            $properties['inputRequests'] = array_is_list($this->inputRequests)
                ? (object) $this->inputRequests
                : $this->inputRequests;
        }
        if ($this->requestState !== '') {
            $properties['requestState'] = $this->requestState;
        }

        return $properties;
    }
}
