<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest;
use Alcedo\Rml\McpServer\Contract\RequireMeta;

/**
 * Wires the request state, input responses, and `_meta` bag a tool, prompt,
 * or resources container asks for, as part of an MCP multi-round-trip
 * exchange, shared by every procedure group whose resolved primitive is not
 * guaranteed to implement either contract.
 */
trait MultiRoundTripWiringTrait
{
    /**
     * @param object|null $primitive The resolved primitive to wire, or null when it could
     *                                not be resolved (a no-op in that case).
     * @param array $inputResponses The client's answers to a previous round of input requests.
     * @param string $requestState The opaque state token carried across round trips.
     * @param array $_meta The request's `_meta` bag.
     *
     * @return void
     */
    private function wireMultiRoundTripRequest(
        ?object $primitive,
        array $inputResponses,
        string $requestState,
        array $_meta
    ): void {
        if ($primitive instanceof MultiRoundTripRequest) {
            $primitive->setInputResponses($inputResponses);
            $primitive->setRequestState($requestState);
        }

        if ($primitive instanceof RequireMeta) {
            $primitive->setMeta($_meta);
        }
    }
}
