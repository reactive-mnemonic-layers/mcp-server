<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\McpServer\Exception\DeliberateErrorException;
use Alcedo\Rml\McpServer\McpErrorCodes;
use Alcedo\Rml\McpServer\Model\ClientCapabilities;
use Alcedo\Rml\McpServer\Result\Result;

/**
 * Keeps a result that asks the client for input from being sent to a client that cannot
 * give it. Shared by the procedures whose tool or container can return such a result.
 *
 * The using class must also use {@see SanitizesCalledCodeErrorsTrait}.
 */
trait ChecksInputRequestsTrait
{
    /**
     * @param Result $result The result that a tool or container returned.
     * @param array $_meta The request's `_meta` bag, with the client's capabilities.
     * @param array $context Identifying context (e.g. the tool or resource), also the
     *                       client-visible data of an internal error.
     *
     * @return void
     *
     * @throws DeliberateErrorException MISSING_REQUIRED_CLIENT_CAPABILITY if the client did not
     *                                  declare what an input request needs, or INTERNAL_ERROR if
     *                                  an input request is not valid.
     */
    private function assertClientSupportsInputRequests(Result $result, array $_meta, array $context): void
    {
        try {
            // Not only InputRequestsResult: a result class of the application can ask for input too.
            $properties = $result->jsonSerialize();
            $inputRequests = $properties['inputRequests'] ?? null;
            if (($properties['resultType'] ?? null) !== 'input_required' || $inputRequests === null) {
                return;
            }

            if (!is_array($inputRequests)) {
                // An object may hold them in another form than the one it is serialized to.
                $inputRequests = (array) json_decode(json_encode($inputRequests, JSON_THROW_ON_ERROR), true);
            }
            $missing = ClientCapabilities::fromMeta($_meta)->missingFor($inputRequests);
        } catch (\Throwable $exception) {
            // The fault of the tool or container, whatever it raised.
            $this->logCalledCodeFailure('error', 'Called code returned invalid input requests', $context, $exception);
            throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, $context);
        }

        if ($missing === []) {
            return;
        }

        $names = [];
        foreach ($missing as $capability => $features) {
            $features = array_keys(get_object_vars($features));
            $names[] = $capability . ($features === [] ? '' : ' (' . implode(', ', $features) . ')');
        }
        $exception = DeliberateErrorException::of(
            McpErrorCodes::MISSING_REQUIRED_CLIENT_CAPABILITY,
            data: ['requiredCapabilities' => $missing],
            message: 'Server requires client capabilities that were not declared: ' . implode(', ', $names)
        );
        // Depends on the client only, hence not a warning.
        $this->logCalledCodeFailure('info', 'The client cannot give the requested input', $context, $exception);

        throw $exception;
    }
}
