<?php

namespace Alcedo\Rml\McpServer\Repository;

use Alcedo\Rml\McpServer\Model\PromptReference;
use Alcedo\Rml\McpServer\Model\ResourceTemplateReference;

/**
 * Interface for resolving argument autocompletion suggestions for a prompt
 * or resource template, as part of an MCP "completion/complete" request.
 */
interface CompletionProvider
{
    /**
     * @param PromptReference|ResourceTemplateReference $ref The prompt or resource template
     *                                                        whose argument is being completed.
     * @param string $argumentName The name of the argument being completed.
     * @param string $argumentValue The value typed so far, to complete against.
     * @param array $contextArguments Previously-resolved arguments, keyed by name, for
     *                                 context-dependent completion.
     *
     * @return array An associative array with a "values" key (string[], at most 100 entries)
     *               and the optional "total" (int) and "hasMore" (bool) pagination hints.
     */
    public function complete(
        PromptReference|ResourceTemplateReference $ref,
        string $argumentName,
        string $argumentValue,
        array $contextArguments = []
    ): array;
}
