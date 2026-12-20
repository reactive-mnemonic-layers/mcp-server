<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Exception\InvalidInputRequestsException;

/**
 * The capabilities a client declared in the `_meta` of a request. They apply to that
 * request only. The server must not ask for input the client did not declare support for,
 * so a tool that has another way to go on can check this first.
 */
final readonly class ClientCapabilities
{
    /**
     * The key of the capabilities in `_meta`.
     */
    private const string META_KEY = 'io.modelcontextprotocol/clientCapabilities';

    /**
     * Constructor method; use {@see self::fromMeta()} instead.
     *
     * @param array $declared The capabilities as the client sent them.
     */
    private function __construct(private array $declared)
    {
        // ...
    }

    /**
     * @param array $meta The request's `_meta` bag, e.g. from {@see RequestMetaAwareTrait::getRequestMeta()}.
     *
     * @return self
     */
    public static function fromMeta(array $meta): self
    {
        $declared = $meta[self::META_KEY] ?? null;

        return new self(is_array($declared) ? $declared : []);
    }

    /**
     * Tells whether the client declared a capability, e.g. `supports('elicitation', 'url')`.
     *
     * @param string $capability The capability, e.g. "elicitation", "sampling" or "roots".
     * @param string|null $feature A part of it, e.g. "form" or "url" of "elicitation", or
     *                             "tools" of "sampling".
     *
     * @return bool
     */
    public function supports(string $capability, ?string $feature = null): bool
    {
        // An empty object arrives as an empty array, and still declares the capability.
        $features = $this->declared[$capability] ?? null;
        if (!is_array($features)) {
            return false;
        }
        if ($feature === null || is_array($features[$feature] ?? null)) {
            return true;
        }

        // Without any mode, "elicitation" stands for forms: that is how it was declared
        // before there were modes.
        return $capability === 'elicitation' && $feature === 'form' && !isset($features['url']);
    }

    /**
     * Finds the capabilities that input requests need and the client did not declare.
     *
     * @param array $inputRequests The input requests, as given to
     *                             {@see \Alcedo\Rml\McpServer\Result\InputRequestsResult}.
     *
     * @return array<string, object> The missing ones, in the shape of the specification's
     *                               `ClientCapabilities`. Empty if none is missing.
     *
     * @throws InvalidInputRequestsException If one of them is not an input request MCP defines.
     */
    public function missingFor(array $inputRequests): array
    {
        $missing = [];
        foreach ($inputRequests as $key => $inputRequest) {
            [$capability, $feature] = $this->requirementOf((string) $key, $inputRequest);
            if ($this->supports($capability, $feature)) {
                continue;
            }

            $missing[$capability] ??= (object) [];
            if ($feature !== null) {
                $missing[$capability]->{$feature} = (object) [];
            }
        }

        return $missing;
    }

    /**
     * @param string $key The key of the input request.
     * @param mixed $inputRequest The input request, as an array or an object that is
     *                            serialized to one.
     *
     * @return array{string, string|null} The capability it needs, and the part of it.
     *
     * @throws InvalidInputRequestsException If it is not an input request MCP defines.
     */
    private function requirementOf(string $key, mixed $inputRequest): array
    {
        try {
            // Looked at as the client would see it.
            $inputRequest = json_decode(json_encode($inputRequest, JSON_THROW_ON_ERROR), true);
        } catch (\JsonException $exception) {
            throw new InvalidInputRequestsException(
                sprintf('Input request "%s" cannot be encoded as JSON: %s', $key, $exception->getMessage())
            );
        }

        $method = is_array($inputRequest) ? $inputRequest['method'] ?? null : null;
        $params = is_array($inputRequest) ? $inputRequest['params'] ?? null : null;
        if (!is_array($params) && $method !== 'roots/list') {
            throw new InvalidInputRequestsException(
                sprintf('Input request "%s" has no "params" object, or a method that MCP does not define', $key)
            );
        }
        $mode = $params['mode'] ?? 'form';

        return match (true) {
            $method === 'elicitation/create' && ($mode === 'form' || $mode === 'url') => ['elicitation', $mode],
            $method === 'sampling/createMessage' => [
                'sampling',
                isset($params['tools']) || isset($params['toolChoice']) ? 'tools' : null,
            ],
            $method === 'roots/list' => ['roots', null],
            default => throw new InvalidInputRequestsException(
                sprintf('Input request "%s" has a method or an elicitation mode that MCP does not define', $key)
            ),
        };
    }
}
