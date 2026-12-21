<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Progress\Progress;

/**
 * Default implementation of the {@see \Alcedo\Rml\McpServer\Contract\RequireProgress}
 * contract, with a method for the tool to report its progress.
 */
trait ProgressAwareTrait
{
    private ?Progress $progress = null;

    public function setProgress(Progress $progress): void
    {
        $this->progress = $progress;
    }

    /**
     * {@see Progress::report()}. Does nothing if the tool is used without a server.
     *
     * @param int|float $progress How much is done. Must increase with every report.
     * @param int|float|null $total How much there is to do, if known.
     * @param string|null $message What the tool is doing, for people.
     *
     * @return void
     */
    protected function reportProgress(
        int|float $progress,
        int|float|null $total = null,
        ?string $message = null
    ): void {
        $this->progress?->report($progress, $total, $message);
    }
}
