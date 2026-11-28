<?php

namespace Alcedo\Rml\McpServer\Exception;

/**
 * Thrown by {@see \Alcedo\Rml\McpServer\Result\Prompt\Prompt::buildPromptMessages()}
 * when the client omitted a required argument. Unlike any other
 * {@see ValidationException} raised while building a prompt (which may carry an
 * internal value and is withheld), its message names only a declared argument and is
 * shown to the client as the reason its `prompts/get` request was invalid.
 */
class MissingPromptArgumentException extends ValidationException
{
    // ...
}
