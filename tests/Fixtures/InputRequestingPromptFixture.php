<?php

namespace Alcedo\Rml\McpServer\Tests\Fixtures;

use Alcedo\Rml\McpServer\Contract\ProvideInputRequests;
use Alcedo\Rml\McpServer\Result\InputRequestsResult;
use Alcedo\Rml\McpServer\Result\Prompt\Prompt;

/**
 * A prompt that asks for the input a closure returns. The closure gets the arguments and the prompt.
 */
class InputRequestingPromptFixture extends Prompt implements ProvideInputRequests
{
    public function __construct(string $name, private readonly \Closure $inputRequests, array $arguments = [], array $messages = [])
    {
        parent::__construct($name, arguments: $arguments, messages: $messages);
    }

    public function getInputRequests(array $arguments): ?InputRequestsResult
    {
        return ($this->inputRequests)($arguments, $this);
    }
}
