<?php

namespace Alcedo\Rml\McpServer\Result;

/**
 * The result returned when a tool pauses execution to ask the client for
 * more input, carrying the pending input requests and the opaque request
 * state needed to resume, as part of an MCP multi-round-trip exchange.
 */
readonly class InputRequestsResult extends Result
{
    /**
     * Constructor method.
     *
     * @param array $inputRequests The input requests to send back to the client.
     * @param string $requestState The opaque state token to be returned with the client's response.
     */
    public function __construct(
        private array $inputRequests,
        private string $requestState
    ) {
        parent::__construct('input_required', []);
    }

    /**
     * @return array The input requests and the request state, as an "inputRequests"/"requestState" pair.
     */
    public function properties(): array
    {
        $properties = [];
        if ($this->inputRequests) {
            $properties['inputRequests'] = $this->inputRequests;
        }
        if ($this->requestState !== '') {
            $properties['requestState'] = $this->requestState;
        }

        return $properties;
    }
}
