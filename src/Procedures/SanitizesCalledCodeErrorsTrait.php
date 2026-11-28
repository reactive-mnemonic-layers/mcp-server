<?php

namespace Alcedo\Rml\McpServer\Procedures;

use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Exception\DeliberateErrorException;
use Alcedo\Rml\McpServer\McpErrorCodes;

/**
 * Shared handling for errors raised by code a procedure CALLS -- a container, a
 * provider, a tool or prompt and their hooks -- as opposed to errors the procedure
 * composes itself ({@see DeliberateErrorException}): their message and data may carry
 * internal details (a DSN, a stored internal URI) and never reach the client as-is.
 *
 * The using class must declare a `?\Psr\Log\LoggerInterface $logger` property.
 */
trait SanitizesCalledCodeErrorsTrait
{
    /**
     * The MCP specification's "Resource not found" error code.
     */
    private const int RESOURCE_NOT_FOUND_CODE = -32002;

    /**
     * Rebuilds an ErrorException raised by called code so that only its code survives:
     * a standard JSON-RPC code keeps its meaning, and an implementation-defined
     * server-error code (-32000 to -32099, which includes every MCP-specific code such
     * as RATE_LIMITED) is kept as-is -- each with this package's own message and only
     * $data. Anything else becomes INTERNAL_ERROR. A RATE_LIMITED one also keeps its
     * integer retry hints. The original stays as the previous exception, server-side.
     *
     * @param ErrorException $exception The error raised by called code.
     * @param array $data The client-visible data, composed by the procedure.
     * @param string $rateLimitMessage The message for a RATE_LIMITED error.
     *
     * @return DeliberateErrorException
     */
    private function sanitizeCalledCodeError(
        ErrorException $exception,
        array $data,
        string $rateLimitMessage = 'Rate limit exceeded'
    ): DeliberateErrorException {
        if (ErrorCodes::isServerError($exception->getCode())) {
            if ($exception->getCode() === McpErrorCodes::RATE_LIMITED->value) {
                // The same retry hints this package's own denial carries, and only as
                // integers, so nothing else can ride along. Read directly: toError()
                // throws for a server-range code with an empty message, and a subclass
                // that skipped the parent constructor never set the property.
                $property = new \ReflectionProperty(ErrorException::class, 'data');
                $original = $property->isInitialized($exception) ? $property->getValue($exception) : [];
                foreach (['limit', 'retryAfterSeconds', 'resetAt'] as $field) {
                    if (is_array($original) && is_int($original[$field] ?? null)) {
                        $data[$field] = $original[$field];
                    }
                }
            }

            return new DeliberateErrorException(
                match ($exception->getCode()) {
                    McpErrorCodes::RATE_LIMITED->value => $rateLimitMessage,
                    // The MCP spec's resource-not-found code keeps its standard message.
                    self::RESOURCE_NOT_FOUND_CODE => 'Resource not found',
                    default => ErrorCodes::CUSTOM_SERVER_ERROR->message(),
                },
                $exception->getCode(),
                $exception,
                $data
            );
        }

        $code = ErrorCodes::fromValue($exception->getCode());
        if ($code !== null && $code !== ErrorCodes::CUSTOM_SERVER_ERROR) {
            return DeliberateErrorException::of($code, $exception, $data);
        }

        return DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, $data);
    }

    /**
     * Logs a failure of called code to the configured logger only -- never to PHP's
     * error_log(), since a client can trigger it at will -- and best-effort: a failing
     * logger never changes the result the client gets. A RATE_LIMITED denial is not
     * logged at all.
     *
     * @param string $level The PSR-3 log level.
     * @param string $message A short, client-independent description.
     * @param array $context Identifying context (e.g. the tool or resource).
     * @param \Throwable $exception The original failure.
     *
     * @return void
     */
    private function logCalledCodeFailure(string $level, string $message, array $context, \Throwable $exception): void
    {
        // A RATE_LIMITED denial is expected traffic, like this package's own denials,
        // and is not logged (or any over-quota client could flood the log).
        if ($exception instanceof ErrorException && $exception->getCode() === McpErrorCodes::RATE_LIMITED->value) {
            return;
        }

        try {
            $this->logger?->log($level, $message, $context + ['exception' => $exception]);
        } catch (\Throwable) {
            // Deliberately ignored, see above.
        }
    }
}
