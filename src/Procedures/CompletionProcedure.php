<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Exception\DeliberateErrorException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\PromptReference;
use Alcedo\Rml\McpServer\Model\ResourceTemplateReference;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Repository\CompletionProvider;
use Alcedo\Rml\McpServer\Result\CompleteResult;
use Psr\Log\LoggerInterface;

/**
 * MCP procedure group exposing the "completion/complete" JSON-RPC method,
 * used by clients to request autocompletion suggestions for a prompt or
 * resource template argument, as defined by the MCP specification.
 */
final class CompletionProcedure implements McpProcedure, McpPrimitive
{
    use SanitizesCalledCodeErrorsTrait;

    /**
     * The maximum number of completion values the MCP specification allows a
     * "completion/complete" result to carry; see {@see \Alcedo\Rml\McpServer\Result\CompleteResult}.
     */
    private const int MAX_VALUES = 100;

    /**
     * Constructor method.
     *
     * @param CompletionProvider $completionProvider The repository used to resolve completions.
     * @param LoggerInterface|null $logger Receives failures of the provider whose details are
     *                                     withheld from the client. Without one they are not
     *                                     recorded (a client can trigger them at will).
     */
    public function __construct(
        private readonly CompletionProvider $completionProvider,
        private readonly ?LoggerInterface $logger = null
    )
    {
        // ...
    }

    /**
     * Resolves autocompletion suggestions for a prompt or resource template argument.
     *
     * @param array $ref The wire representation of the reference being completed,
     *                    discriminated by its "type" ("ref/prompt" or "ref/resource").
     * @param array $argument The argument being completed, with "name" and "value" keys.
     * @param array $context Additional context, with an optional "arguments" map of
     *                        previously-resolved argument values.
     * @param array $_meta The request's `_meta` bag.
     *
     * @return CompleteResult
     *
     * @throws ErrorException
     */
    public function complete(array $ref, array $argument, array $context = [], array $_meta = []): CompleteResult
    {
        // This package's own validation of the CLIENT's parameters, outside the provider's
        // try below: its message describes that input, so it is shown.
        try {
            $reference = $this->resolveReference($ref);
            if (!is_string($argument['name'] ?? null) || !is_string($argument['value'] ?? null)) {
                throw new ValidationException('The argument must have a "name" and a "value", both strings');
            }
            if (!is_array($context['arguments'] ?? [])) {
                throw new ValidationException('The context arguments must be an object');
            }
        } catch (ValidationException $exception) {
            throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, [
                'ref' => $ref,
                'argument' => $argument,
                'validation_message' => $exception->getMessage(),
            ]);
        }

        try {
            $completion = $this->completionProvider->complete(
                $reference,
                $argument['name'],
                $argument['value'],
                $context['arguments'] ?? []
            );

            $values = array_values($completion['values'] ?? []);
            $hasMore = $completion['hasMore'] ?? null;
            if (count($values) > self::MAX_VALUES) {
                $values = array_slice($values, 0, self::MAX_VALUES);
                $hasMore = true;
            }

        } catch (ErrorException $exception) {
            // Raised by the provider, not composed here: only its code reaches the client.
            $this->logCalledCodeProtocolError('warning', 'Completion provider raised a protocol error', ['ref' => $ref], $exception);
            throw $this->sanitizeCalledCodeError($exception, ['ref' => $ref]);
        } catch (ValidationException $exception) {
            // From the provider: its message may carry an internal value, so it is
            // withheld and logged.
            $this->logCalledCodeFailure('info', 'Completion provider rejected the request', ['ref' => $ref], $exception);
            throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, ['ref' => $ref]);
        }

        // Outside the provider's try: values that do not make a valid result are the
        // provider's fault (INTERNAL_ERROR), not the client's invalid params.
        return $this->buildResultFromCalledCode(
            fn (): CompleteResult => new CompleteResult('complete', $values, $completion['total'] ?? null, $hasMore),
            ['ref' => $ref]
        );
    }

    /**
     * Resolves the wire representation of a "completion/complete" request's `ref`
     * parameter into its corresponding reference type, by its "type" discriminator.
     *
     * @param array $ref The decoded `ref` parameter.
     *
     * @return PromptReference|ResourceTemplateReference
     *
     * @throws ValidationException If the "type" discriminator is missing or unrecognized.
     */
    private function resolveReference(array $ref): PromptReference|ResourceTemplateReference
    {
        return match ($ref['type'] ?? null) {
            'ref/prompt' => PromptReference::fromArray($ref),
            'ref/resource' => ResourceTemplateReference::fromArray($ref),
            default => throw new ValidationException(sprintf(
                'Unrecognized completion reference type "%s"',
                is_string($ref['type'] ?? '') ? $ref['type'] ?? '' : get_debug_type($ref['type'])
            )),
        };
    }

    /**
     * @param Server $server The server the procedures are being registered for.
     *
     * @return array
     */
    public function getProceduresMap(Server $server): array
    {
        return [
            'completion/complete' => [static::class, 'complete'],
        ];
    }

    /**
     * @return string The primitive name under which the capabilities are advertised.
     */
    public function name(): string
    {
        return 'completions';
    }

    /**
     * @return array The capability flags advertised for the completions primitive. Always
     *               empty: the MCP specification declares "completions" as a flag-less
     *               capability object.
     */
    public function capabilities(): array
    {
        return [];
    }
}
