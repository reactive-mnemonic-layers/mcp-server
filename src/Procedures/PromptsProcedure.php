<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Exception\DeliberateErrorException;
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
     */
    public function list(array $_meta, string $cursor = ''): ListPromptsResult
    {
        return new ListPromptsResult(
            'complete',
            $this->promptsContainer->list($cursor)
        );
    }

    /**
     * Resolves a prompt into its built messages, wiring the request state, input
     * responses, and `_meta` it carries into the {@see Prompt} before building it.
     * The prompt's own contributed `_meta` is merged in afterward, with the
     * `com.alcedo-rml/` namespace this package reserves for its own `_meta`
     * extensions stripped first — see {@see ReservedMetaTrait}.
     *
     * @param string $name The prompt name to resolve.
     * @param array $arguments Arguments used to build the prompt's messages.
     * @param string $requestState Request state if a multi-round-trip request is used.
     * @param array $inputResponses The client's answers to a previous round of input requests.
     * @param array $_meta The request's `_meta` bag.
     *
     * @return Result
     *
     * @throws ErrorException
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
            /** @var Prompt $prompt */
            $prompt = $this->promptsContainer->get($name);
            $prompt->setInputResponses($inputResponses);
            $prompt->setRequestState($requestState);
            $prompt->setMeta($_meta);

            // This package's own check of the CLIENT's arguments, done here so its
            // message is composed by this procedure and can be shown (it names only a
            // declared argument). Prompt::buildPromptMessages() would raise the same, but
            // as a ValidationException indistinguishable from one its message building
            // raises from server-side data.
            // Only for a prompt with messages, matching buildPromptMessages()'s own early
            // return: one whose messages come in a later round is not rejected here.
            foreach ($prompt->messages ? $prompt->arguments : [] as $promptArgument) {
                if ($promptArgument->required && !array_key_exists($promptArgument->name, $arguments)) {
                    throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, null, [
                        'prompt' => $name,
                        'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE),
                        'validation_message' => sprintf('Argument "%s" is required.', $promptArgument->name),
                    ]);
                }
            }

            // Build the messages with the provided arguments
            $prompt->buildPromptMessages($arguments);

            $this->mergeProvidedMeta($meta, $prompt->getMeta());

            return new GetPromptResult('complete', $prompt->messages, $prompt->description, $meta);
        } catch (DeliberateErrorException $exception) {
            throw $exception;
        } catch (ErrorException $exception) {
            // Raised by the container or the prompt, not composed here: only its code
            // reaches the client.
            $this->logCalledCodeFailure('warning', 'Prompt raised a protocol error', ['prompt' => $name], $exception);
            throw $this->sanitizeCalledCodeError($exception, ['prompt' => $name]);
        } catch (ValidationException $exception) {
            // From the container, the prompt's hooks, or its message building (e.g. a
            // model built from server-side data): still the request being rejected, but
            // its message may carry an internal value, so it is withheld and logged.
            $this->logCalledCodeFailure('warning', 'Prompt rejected the request', ['prompt' => $name], $exception);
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
