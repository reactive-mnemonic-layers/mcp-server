<?php

namespace Alcedo\Rml\McpServer\Transport;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

abstract class BaseTransport implements TransportInterface
{
    public function __construct(protected ?LoggerInterface $logger = null)
    {
        // ...
    }

    protected function log(string $message, LogLevel|string $level = LogLevel::DEBUG): void
    {
        $this->logger?->log($level, $message);
    }
}
