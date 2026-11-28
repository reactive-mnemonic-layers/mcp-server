<?php

namespace Alcedo\Rml\McpServer\Tests\Fixtures;

use Psr\Log\AbstractLogger;

/**
 * A PSR-3 logger that keeps every record, for asserting what a procedure logged.
 */
class RecordingLogger extends AbstractLogger
{
    /** @var array<int, array{0: mixed, 1: string|\Stringable, 2: array}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, $message, $context];
    }
}
