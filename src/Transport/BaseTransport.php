<?php

namespace Alcedo\Rml\McpServer\Transport;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Base implementation shared by all transports, providing optional PSR-3
 * logging support to concrete transport implementations.
 */
abstract class BaseTransport implements TransportInterface
{
    /**
     * Creates a new transport.
     *
     * @param LoggerInterface|null $logger Optional logger used to record transport activity.
     */
    public function __construct(protected ?LoggerInterface $logger = null)
    {
        // ...
    }

    /**
     * Logs a message through the configured logger, if any.
     *
     * @param string $message The message to log.
     * @param LogLevel|string $level The severity level of the message.
     * @param array $context The context of the message
     *
     * @return void
     */
    protected function log(string $message, LogLevel|string $level = LogLevel::DEBUG, array $context = []): void
    {
        $this->logger?->log($level, $message, $context);
    }
}
