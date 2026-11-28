<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Thrown by {@see \Alcedo\Rml\McpServer\Result\Prompt\Prompt::buildPromptMessages()}
 * when the client omitted a required argument. Unlike any other
 * {@see ValidationException} raised while building a prompt (which may carry an
 * internal value and is withheld), it carries only the argument's NAME: the procedure
 * composes the client-visible message itself, and only for an argument the prompt
 * actually declares -- so even an instance thrown from elsewhere (a container, a
 * hook) cannot carry arbitrary text to the client.
 */
final class MissingPromptArgumentException extends ValidationException
{
    /**
     * @param string $argumentName The required argument the client omitted.
     */
    private function __construct(public readonly string $argumentName)
    {
        parent::__construct(sprintf('Argument "%s" is required.', $argumentName));
    }

    /**
     * @param string $argumentName The required argument the client omitted.
     *
     * @return self
     */
    public static function forArgument(string $argumentName): self
    {
        return new self($argumentName);
    }
}
