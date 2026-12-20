<?php

namespace Alcedo\Rml\McpServer\Tests\Fixtures;

use Alcedo\Rml\McpServer\Contract\RequireProgress;
use Alcedo\Rml\McpServer\Model\ProgressAwareTrait;
use Alcedo\Rml\McpServer\Progress\Progress;

/**
 * A tool whose closure gets what it reports to.
 */
class ProgressTool implements RequireProgress
{
    use ProgressAwareTrait;

    /**
     * @param \Closure(Progress, int): mixed $run
     */
    public function __construct(private readonly \Closure $run)
    {
    }

    public function __invoke(int $number = 0): mixed
    {
        return ($this->run)($this->progress, $number);
    }
}
