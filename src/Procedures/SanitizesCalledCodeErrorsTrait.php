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
     * Rebuilds an ErrorException raised by called code so that only its code survives,
     * with this package's own message and only $data. A code that must not be sent is
     * replaced first (see {@see McpErrorCodes::toAllowedCode()}), and one that is neither
     * a standard JSON-RPC code, a server-error code (-32000 to -32099) nor RATE_LIMITED
     * becomes INTERNAL_ERROR. A RATE_LIMITED one also keeps its integer retry hints, and a
     * MISSING_REQUIRED_CLIENT_CAPABILITY one the names of the capabilities. The original stays as the previous exception, server-side.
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
        if ($exception->getCode() === McpErrorCodes::MISSING_REQUIRED_CLIENT_CAPABILITY->value) {
            $original = $this->originalData($exception);
            $missing = $this->capabilityNames(is_array($original) ? $original['requiredCapabilities'] ?? null : null);

            // MCP requires the capabilities in this error. Without them it would not tell the
            // client anything.
            return $missing === []
                ? DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, $data)
                : $this->missingCapabilityError($missing, $exception);
        }

        if ($exception->getCode() === McpErrorCodes::RATE_LIMITED->value) {
            // The same retry hints this package's own denial carries, and only as
            // integers, so nothing else can ride along.
            $original = $this->originalData($exception);
            foreach (['limit', 'retryAfterSeconds', 'resetAt'] as $field) {
                if (is_array($original) && is_int($original[$field] ?? null)) {
                    $data[$field] = $original[$field];
                }
            }

            return DeliberateErrorException::of(McpErrorCodes::RATE_LIMITED, $exception, $data, $rateLimitMessage);
        }

        $code = McpErrorCodes::toAllowedCode($exception->getCode());
        if (ErrorCodes::isServerError($code)) {
            return new DeliberateErrorException(
                ErrorCodes::CUSTOM_SERVER_ERROR->message(),
                $code,
                $exception,
                $data
            );
        }

        $standardCode = ErrorCodes::fromValue($code);
        if ($standardCode !== null && $standardCode !== ErrorCodes::CUSTOM_SERVER_ERROR) {
            return DeliberateErrorException::of($standardCode, $exception, $data);
        }

        return DeliberateErrorException::of(ErrorCodes::INTERNAL_ERROR, $exception, $data);
    }

    /**
     * Reads the data of an ErrorException directly: toError() can throw, and a subclass that
     * skipped the parent constructor never set the property.
     *
     * @param ErrorException $exception The error raised by called code.
     *
     * @return mixed The data, which must not reach the client unchecked.
     */
    private function originalData(ErrorException $exception): mixed
    {
        $property = new \ReflectionProperty(ErrorException::class, 'data');

        return $property->isInitialized($exception) ? $property->getValue($exception) : [];
    }

    /**
     * Takes the capabilities MCP defines, and the names of extensions, out of what called code
     * gave as `requiredCapabilities`. Any settings in them are dropped.
     *
     * @param mixed $capabilities The capabilities, in the shape of MCP's `ClientCapabilities`.
     *
     * @return array<string, object> The capabilities, with the features of each.
     */
    private function capabilityNames(mixed $capabilities): array
    {
        $names = [];
        $known = [
            'elicitation' => '/^(form|url)$/D',
            'sampling' => '/^(tools|context)$/D',
            'roots' => '/(*FAIL)/',
            'extensions' => '#^[a-z0-9.-]+/[a-z0-9._-]+$#Di',
        ];
        $capabilities = is_object($capabilities) ? get_object_vars($capabilities) : $capabilities;
        foreach (is_array($capabilities) ? $capabilities : [] as $capability => $features) {
            if (!isset($known[$capability]) || (!is_array($features) && !is_object($features))) {
                continue;
            }

            $features = array_keys(is_object($features) ? get_object_vars($features) : $features);
            $features = preg_grep($known[$capability], array_map(strval(...), $features));
            if ($features !== [] || $capability !== 'extensions') {
                $names[$capability] = (object) array_map(static fn (): object => (object) [], array_flip($features));
            }
        }

        return $names;
    }

    /**
     * @param array<string, object> $missing The capabilities the client did not declare, with
     *                                       the features of each.
     * @param \Throwable|null $previous The underlying failure, kept server-side only.
     *
     * @return DeliberateErrorException
     */
    private function missingCapabilityError(array $missing, ?\Throwable $previous = null): DeliberateErrorException
    {
        $names = [];
        foreach ($missing as $capability => $features) {
            $features = array_keys(get_object_vars($features));
            $names[] = $capability . ($features === [] ? '' : ' (' . implode(', ', $features) . ')');
        }

        return DeliberateErrorException::of(
            McpErrorCodes::MISSING_REQUIRED_CLIENT_CAPABILITY,
            $previous,
            ['requiredCapabilities' => $missing],
            'Server requires client capabilities that were not declared: ' . implode(', ', $names)
        );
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
