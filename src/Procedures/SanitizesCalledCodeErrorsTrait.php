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
     * @param array<int, string> $serverCodeMessages Standard messages for other
     *                                               server-range codes the procedure
     *                                               knows (e.g. "Resource not found").
     *
     * @return DeliberateErrorException
     */
    private function sanitizeCalledCodeError(
        ErrorException $exception,
        array $data,
        string $rateLimitMessage = 'Rate limit exceeded',
        array $serverCodeMessages = []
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
                $exception->getCode() === McpErrorCodes::RATE_LIMITED->value
                    ? $rateLimitMessage
                    : ($serverCodeMessages[$exception->getCode()] ?? ErrorCodes::CUSTOM_SERVER_ERROR->message()),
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
     * Logs an ErrorException that called code raised and the client is about to receive
     * (sanitized). A RATE_LIMITED denial is expected traffic, like this package's own
     * denials, so it is logged at debug only.
     *
     * @param string $level The PSR-3 log level.
     * @param string $message A short, client-independent description.
     * @param array $context Identifying context.
     * @param ErrorException $exception The error being passed to the client.
     *
     * @return void
     */
    private function logCalledCodeProtocolError(string $level, string $message, array $context, ErrorException $exception): void
    {
        // A RATE_LIMITED one is logged at debug: quiet enough that an over-quota client
        // cannot flood the log, yet still visible when an upstream dependency throttling
        // the called code is what produced it.
        $this->logCalledCodeFailure(
            $exception->getCode() === McpErrorCodes::RATE_LIMITED->value ? 'debug' : $level,
            $message,
            $context,
            $exception
        );
    }

    /**
     * Builds this package's result object out of what called code returned. A
     * ValidationException there means the called code returned something that is not a
     * valid result (e.g. a resources container returning entries that are not resource
     * contents): a server-side fault, not the client's invalid params -- INTERNAL_ERROR,
     * logged at error.
     *
     * @template T
     *
     * @param callable(): T $build Builds the result.
     * @param array $context Identifying context, also the client-visible data.
     *
     * @return T
     */
    private function buildResultFromCalledCode(callable $build, array $context): mixed
    {
        try {
            return $build();
        } catch (\Alcedo\Rml\McpServer\Exception\ValidationException $exception) {
            $this->logCalledCodeFailure('error', 'Called code returned an invalid result', $context, $exception);
            throw DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, $context);
        }
    }

    /**
     * Runs a container's listing method (e.g. `list($cursor)`), so that what it raises
     * is translated the way every other call into a container is: an ErrorException
     * keeps only its code (logged at warning, or debug for RATE_LIMITED), and a
     * ValidationException becomes INVALID_PARAMS without its message (logged at info:
     * the typical cause is a cursor the container cannot decode, which a client can
     * send at will). Without this, the JSON-RPC server sends an ErrorException's
     * message and data to the client as they are.
     *
     * @template T
     *
     * @param callable(): T $list Calls the container's listing method.
     * @param string $container Names the container in the log, e.g. "Resources container".
     * @param array $context Identifying context, also the client-visible data.
     *
     * @return T
     *
     * @throws DeliberateErrorException If the container raises an ErrorException or a
     *                                  ValidationException.
     */
    private function listFromCalledCode(callable $list, string $container, array $context): mixed
    {
        try {
            return $list();
        } catch (ErrorException $exception) {
            $this->logCalledCodeProtocolError('warning', $container . ' raised a protocol error', $context, $exception);
            throw $this->sanitizeCalledCodeError($exception, $context);
        } catch (\Alcedo\Rml\McpServer\Exception\ValidationException $exception) {
            $this->logCalledCodeFailure('info', $container . ' rejected the request', $context, $exception);
            throw DeliberateErrorException::of(ErrorCodes::INVALID_PARAMS, $exception, $context);
        }
    }

    /**
     * Logs a failure of called code to the configured logger only -- never to PHP's
     * error_log(), since a client can trigger it at will -- and best-effort: a failing
     * logger never changes the result the client gets.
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
        try {
            $this->logger?->log($level, $message, $context + ['exception' => $exception]);
        } catch (\Throwable) {
            // Deliberately ignored, see above.
        }
    }
}
