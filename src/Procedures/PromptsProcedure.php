<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\ProvideInputRequests;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Exception\DeliberateErrorException;
use Alcedo\Rml\McpServer\Exception\InvalidInputRequestsException;
use Alcedo\Rml\McpServer\Exception\MissingPromptArgumentException;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\ReservedMetaTrait;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Result\Prompt\GetPromptResult;
use Alcedo\Rml\McpServer\Result\Prompt\ListPromptsResult;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use Alcedo\Rml\McpServer\Result\Result;
use Psr\Log\LoggerInterface;

/**
 * MCP procedure group exposing the "prompts/*" JSON-RPC methods: "prompts/list"
 * used by clients to discover the prompts available on the server, and
 * "prompts/get" used to resolve one of them into its messages.
 */
class PromptsProcedure implements McpProcedure, ServerAware, McpPrimitive
{
    use ServerAwareTrait;
    use ReservedMetaTrait;
    use SanitizesCalledCodeErrorsTrait;
    use ChecksInputRequestsTrait;

    /**
     * Constructor method.
     *
     * @param PromptsContainer $promptsContainer The repository used to look up prompts.
     * @param LoggerInterface|null $logger Receives failures of the container or prompt whose
     *                                     details are withheld from the client. Without one
     *                                     they are not recorded (a client can trigger them).
     */
    public function __construct(
        private readonly PromptsContainer $promptsContainer,
        private readonly ?LoggerInterface $logger = null
    )
    {
        // ...
    }

    /**
     * Returns a page of the prompts available on the server.
     *
     * @param array $_meta The request's `_meta` bag.
     * @param string $cursor An opaque cursor identifying the page of prompts to return; empty
     *                       starts from the first page.
     *
     * @return ListPromptsResult The prompts for the requested page.
     *
     * @throws ErrorException If the container fails; only the error code of what it
     *                        raised reaches the client.
     */
    public function list(array $_meta, string $cursor = ''): ListPromptsResult
    {
        return new ListPromptsResult(
            'complete',
            $this->listFromCalledCode(
                fn (): array => $this->promptsContainer->list($cursor),
                'Prompts container',
                ['cursor' => $cursor]
            )
        );
    }

    /**
     * Resolves a prompt into its built messages, wiring the request state, input
     * responses, and `_meta` it carries into the {@see Prompt} before building it.
     * The prompt's own contributed `_meta` is merged in afterward, with the
     * `com.alcedo-rml/` namespace this package reserves for its own `_meta`
     * extensions stripped first — see {@see ReservedMetaTrait}.
     *
     * A prompt that implements {@see ProvideInputRequests} may ask the client for input
     * instead. That result is sent as is, without the `_meta` of the server or the prompt,
     * as for a tool or resources container.
     *
     * @param string $name The prompt name to resolve.
     * @param array $arguments Arguments used to build the prompt's messages.
     * @param string $requestState Request state if a multi-round-trip request is used.
     * @param array $inputResponses The client's answers to a previous round of input requests.
     * @param array $_meta The request's `_meta` bag.
     *
     * @return Result A {@see GetPromptResult}, or the input the prompt asks the client for.
     *
     * @throws ErrorException INVALID_PARAMS, among others, when the container returns
     *                        anything other than a {@see Prompt} (e.g. null) for $name.
     *                        MISSING_REQUIRED_CLIENT_CAPABILITY when the prompt asks for input
     *                        the client did not declare support for.
     */
    public function get(
        string $name,
        array $arguments = [],
        string $requestState = '',
        array $inputResponses = [],
        array $_meta = []
    ): Result {
        $meta = $this->getServer()->meta();
        try {
            $prompt = $this->promptsContainer->get($name);
            if (!$prompt instanceof Prompt) {
                // A container that answers an unknown name with null (or anything that is
                // not a Prompt) instead of throwing: the client named a prompt that does
                // not exist, which MCP reports as INVALID_PARAMS. Composed here, so the
                // client's own prompt name is the only value it carries.
                $this->logCalledCodeFailure('info', 'Prompt not found', ['prompt' => $name], new ValidationException(
                    sprintf('Prompts container returned %s instead of a prompt', get_debug_type($prompt))
                ));
                throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, null, [
                    'prompt' => $name,
                    'validation_message' => sprintf('Unknown prompt "%s".', $name),
                ]);
            }
            $prompt->setInputResponses($inputResponses);
            $prompt->setRequestState($requestState);
            $prompt->setMeta($_meta);

            $inputRequests = $prompt instanceof ProvideInputRequests ? $prompt->getInputRequests($arguments) : null;
            if ($inputRequests !== null) {
                $this->assertClientSupportsInputRequests($inputRequests, $_meta, ['prompt' => $name]);

                return $inputRequests;
            }

            // Build the messages with the provided arguments
            $prompt->buildPromptMessages($arguments);

            $this->mergeProvidedMeta($meta, $prompt->getMeta());

            return new GetPromptResult('complete', $prompt->messages, $prompt->description, $meta);
        } catch (DeliberateErrorException $exception) {
            // Composed above (an unknown prompt, or input the client cannot give): passed
            // to the client as-is, not sanitized by the ErrorException branch below.
            throw $exception;
        } catch (MissingPromptArgumentException $exception) {
            // The prompt's own check of the CLIENT's arguments. Only the argument's name
            // is taken from it, and only when the prompt really declares that argument;
            // the message is composed here, so nothing else the exception carries -- it
            // could have been thrown by the container or a hook -- reaches the client.
            // Raised from buildPromptMessages() itself, so a subclass that supplies
            // defaults or builds its messages lazily keeps working exactly as before.
            // ...and only when the client really left it out.
            $declared = isset($prompt)
                && !array_key_exists($exception->argumentName, $arguments)
                && in_array(
                    $exception->argumentName,
                    array_map(static fn ($argument): string => $argument->name, $prompt->arguments),
                    true
                );
            if (!$declared) {
                $this->logCalledCodeFailure('info', 'Prompt rejected the request', ['prompt' => $name], $exception);
                throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, ['prompt' => $name]);
            }

            throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, [
                'prompt' => $name,
                'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE),
                'validation_message' => sprintf('Argument "%s" is required.', $exception->argumentName),
            ]);
        } catch (ErrorException $exception) {
            // Raised by the container or the prompt, not composed here: only its code
            // reaches the client.
            $this->logCalledCodeProtocolError('warning', 'Prompt raised a protocol error', ['prompt' => $name], $exception);
            throw $this->sanitizeCalledCodeError($exception, ['prompt' => $name]);
        } catch (InvalidInputRequestsException $exception) {
            $this->logCalledCodeFailure('error', 'Called code returned invalid input requests', ['prompt' => $name], $exception);
            throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, ['prompt' => $name]);
        } catch (ValidationException $exception) {
            // From the container, the prompt's hooks, or its message building (e.g. a
            // model built from server-side data): still the request being rejected, but
            // its message may carry an internal value, so it is withheld and logged.
            $this->logCalledCodeFailure('info', 'Prompt rejected the request', ['prompt' => $name], $exception);
            throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, ['prompt' => $name]);
        }
    }

    /**
     * @param Server $server The server the procedures are being registered for.
     *
     * @return array
     */
    public function getProceduresMap(Server $server): array
    {
        return [
            'prompts/list' => [static::class, 'list'],
            'prompts/get' => [static::class, 'get'],
        ];
    }

    /**
     * @return string The primitive name under which the capabilities are advertised.
     */
    public function name(): string
    {
        return 'prompts';
    }

    /**
     * @return array The capability flags advertised for the prompts primitive. Empty: see
     *               {@see \Alcedo\Rml\McpServer\Procedures\ToolsProcedure::capabilities()}.
     */
    public function capabilities(): array
    {
        return [];
    }
}
