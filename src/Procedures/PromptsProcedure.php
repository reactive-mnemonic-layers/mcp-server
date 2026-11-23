<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\McpPrimitive;
use Alcedo\Rml\McpServer\Contract\McpProcedure;
use Alcedo\Rml\McpServer\Contract\ServerAware;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\ReservedMetaTrait;
use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Model\ServerAwareTrait;
use Alcedo\Rml\McpServer\Repository\PromptsContainer;
use Alcedo\Rml\McpServer\Result\Prompt\GetPromptResult;
use Alcedo\Rml\McpServer\Result\Prompt\ListPromptsResult;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;
use Alcedo\Rml\McpServer\Result\Result;

/**
 * MCP procedure group exposing the "prompts/*" JSON-RPC methods: "prompts/list"
 * used by clients to discover the prompts available on the server, and
 * "prompts/get" used to resolve one of them into its messages.
 */
class PromptsProcedure implements McpProcedure, ServerAware, McpPrimitive
{
    use ServerAwareTrait;
    use ReservedMetaTrait;

    /**
     * Constructor method.
     *
     * @param PromptsContainer $promptsContainer The repository used to look up prompts.
     */
    public function __construct(private readonly PromptsContainer $promptsContainer)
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

            // Build the messages with the provided arguments
            $prompt->buildPromptMessages($arguments);

            $meta += $this->withoutReservedMetaKeys($prompt->getMeta());

            return new GetPromptResult('complete', $prompt->messages, $prompt->description, $meta);
        } catch (ValidationException $exception) {
            throw ErrorException::fromErrorCode(ErrorCodes::INVALID_PARAMS, $exception, [
                'prompt' => $name,
                'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE),
                'validation_message' => $exception->getMessage(),
            ]);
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
