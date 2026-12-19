<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Validator\SchemaValidator;

/**
 * Builds an "elicitation/create" request, as defined by the MCP specification:
 * a server-initiated request asking the client to collect additional
 * structured input from the user, either through a form built from a JSON
 * Schema, or by directing the user to a url.
 *
 * Used by a {@see \Alcedo\Rml\McpServer\Contract\MultiRoundTripRequest} tool,
 * prompt, or resources container to describe the input it is asking for; the
 * instance is placed, as-is, into an {@see \Alcedo\Rml\McpServer\Result\InputRequestsResult}'s
 * `inputRequests` map.
 */
final readonly class ElicitRequest implements \JsonSerializable
{
    /**
     * Constructor method; use {@see self::form()} or {@see self::url()} instead.
     *
     * @param array $params The request's `params`, already in their wire shape.
     */
    private function __construct(private array $params)
    {
        // ...
    }

    /**
     * Builds a form-mode elicitation request, asking the client to collect
     * input matching a JSON Schema object.
     *
     * @param string $message A human-readable message explaining what input is being requested.
     * @param array $requestedSchema A JSON Schema object describing the requested input.
     *
     * @return self
     *
     * @throws ValidationException If the requested schema is not a JSON Schema object.
     */
    public static function form(string $message, array $requestedSchema): self
    {
        (new SchemaValidator())->validate($requestedSchema, 'Elicitation requested schema');

        if (($requestedSchema['properties'] ?? null) === []) {
            // For a plain confirmation. Would be sent as a JSON array otherwise.
            $requestedSchema['properties'] = (object) [];
        }

        return new self([
            'mode' => 'form',
            'message' => $message,
            'requestedSchema' => $requestedSchema,
        ]);
    }

    /**
     * Builds a url-mode elicitation request, directing the client to open a
     * url for the user to complete out-of-band (e.g. an OAuth consent flow).
     *
     * @param string $message A human-readable message explaining what the url is for.
     * @param string $url The url the user should be directed to.
     *
     * @return self
     *
     * @throws ValidationException If the url is empty.
     */
    public static function url(string $message, string $url): self
    {
        if (trim($url) === '') {
            throw new ValidationException('Elicitation request url must not be empty');
        }

        return new self([
            'mode' => 'url',
            'message' => $message,
            'url' => $url,
        ]);
    }

    /**
     * Serializes the request into the shape expected under an
     * {@see \Alcedo\Rml\McpServer\Result\InputRequestsResult}'s `inputRequests` map.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        return [
            'method' => 'elicitation/create',
            'params' => $this->params,
        ];
    }
}
