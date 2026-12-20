<?php

namespace Alcedo\Rml\McpServer\Transport;

use Alcedo\Rml\JsonRpc\DTO\BatchResponse;
use Alcedo\Rml\JsonRpc\DTO\ErrorCodes;
use Alcedo\Rml\JsonRpc\DTO\Request;
use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\JsonRpc\Exception\ErrorException;
use Alcedo\Rml\McpServer\Contract\ProgressTransport;
use Alcedo\Rml\McpServer\Contract\StreamingTransport;
use Alcedo\Rml\McpServer\Exception\BatchRequestNotSupportedException;
use Alcedo\Rml\McpServer\Exception\EndOfInputException;
use Alcedo\Rml\McpServer\Exception\InputReadFailedException;
use Alcedo\Rml\McpServer\Exception\InvalidRequestException;
use Alcedo\Rml\McpServer\Exception\OutputWriteFailedException;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Progress\ToolRun;
use Alcedo\Rml\McpServer\Subscription\Subscription;
use Psr\Log\LogLevel;

/**
 * Transport that reads newline-delimited JSON-RPC requests from an input
 * stream and writes responses to an output stream (e.g. STDIN/STDOUT), one
 * message per line, as the MCP specification's stdio transport requires.
 *
 * Reads exactly one message per {@see self::read()} call; running a stdio
 * server for its whole lifetime means calling {@see
 * \Alcedo\Rml\McpServer\McpServer::handle()} repeatedly until {@see
 * self::read()} signals end-of-file by throwing {@see EndOfInputException}
 * — see {@see \Alcedo\Rml\McpServer\McpServer::serve()}, which does exactly
 * that.
 *
 * Assumes the input stream is in blocking mode (the default, and the only
 * mode a real subprocess's STDIN is ever opened in): {@see self::read()}
 * treats `fgets()` returning `false` as end-of-file. A non-blocking stream,
 * where `false` can also mean "no data available yet", is not supported.
 *
 * While subscriptions are open, {@see self::read()} sends their notifications until the
 * next message arrives. It needs stream_select() to notice that; where the input does not
 * support it (pipes on Windows), notifications are only sent when a message arrives.
 */
class StdioTransport extends BaseTransport implements StreamingTransport, ProgressTransport
{
    /**
     * @var Subscription[] The open subscriptions. They all share the one output stream.
     */
    private array $subscriptions = [];

    /**
     * Ensures the input is a readable stream resource.
     *
     * @return void
     *
     * @throws \Alcedo\Rml\JsonRpc\Exception\ErrorException If the input is not a readable stream.
     */
    public function validateInput(): void
    {
        $message = '';
        if (!is_resource($this->input)) {
            $message = 'The input stream must be of type resource';
        } else {
            $meta = stream_get_meta_data($this->input);
            $readableModes = '/(r|w\+|a\+|x\+|c\+)/';
            if (!preg_match($readableModes, $meta['mode'])) {
                $message = 'The input is not readable';
            }
        }

        if ($message) {
            $this->log($message, LogLevel::ERROR);

            throw ErrorException::fromErrorCode(ErrorCodes::INTERNAL_ERROR, data: [
                'message' => $message,
            ]);
        }
    }

    /**
     * Reads and decodes exactly one newline-delimited JSON-RPC message from the input
     * stream, skipping any blank lines in between.
     *
     * @return Request
     *
     * @throws EndOfInputException When the input stream has reached end-of-file. The
     *                              clean, expected signal to stop calling {@see
     *                              \Alcedo\Rml\McpServer\McpServer::handle()} in a loop
     *                              (see examples/stdio.php), not a failure.
     * @throws InputReadFailedException When the input stream is invalid, or the line read
     *                                   is not valid JSON.
     * @throws BatchRequestNotSupportedException When the line is a JSON-RPC batch; the MCP
     *                                            specification's stdio transport carries
     *                                            exactly one message per line.
     * @throws InvalidRequestException When the line is JSON but not a valid JSON-RPC request.
     */
    public function read(): Request
    {
        if (!is_resource($this->input)) {
            throw new InputReadFailedException('Input stream is invalid');
        }

        $line = $this->readNonBlankLine();

        $json = json_decode($line, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $message = 'Invalid JSON: ' . json_last_error_msg();
            $this->log($message, LogLevel::ERROR);

            throw new InputReadFailedException($message);
        }

        $request = $this->createRequest($json, 'line');

        $this->log('Bytes read from input: ' . strlen($line));
        $this->log('Input read successfully', context: $request->jsonSerialize());

        return $request;
    }

    /**
     * Reads lines from the input stream, skipping any that are blank once trimmed, until
     * either a non-blank line is found or the stream reaches end-of-file.
     *
     * @return string The first non-blank line read, with its trailing newline removed.
     *
     * @throws EndOfInputException When the input stream reaches end-of-file before a
     *                              non-blank line is found.
     */
    private function readNonBlankLine(): string
    {
        while (true) {
            try {
                $this->sendNotificationsUntilInput();
            } catch (OutputWriteFailedException $exception) {
                // A client that is gone has closed the input too, which is the normal end.
                if ($this->hasInput(0) && fgets($this->input) === false) {
                    break;
                }

                throw $exception;
            }
            $line = fgets($this->input);
            if ($line === false) {
                break;
            }
            $line = trim($line);
            if ($line !== '') {
                return $line;
            }
        }

        $this->log('Input stream reached end-of-file', LogLevel::DEBUG);
        $this->endSubscriptions();

        throw new EndOfInputException('Input stream reached end-of-file');
    }

    /**
     * Opens a subscription: sends its acknowledgment now, and its notifications while
     * waiting for input.
     *
     * @param Subscription $subscription The subscription, already opened.
     *
     * @return void
     *
     * @throws OutputWriteFailedException If the output stream fails.
     */
    public function stream(Subscription $subscription): void
    {
        // A client must not reuse the id of an open request. If it does, the messages of
        // the two could not be told apart, so only the new one goes on.
        $this->cancel($subscription->id());

        $this->subscriptions[] = $subscription;
        $this->sendMessages($subscription);
    }

    /**
     * @inheritDoc
     */
    public function acceptsProgress(): bool
    {
        return true;
    }

    /**
     * Runs the tool to its end. Its reports are sent as they come.
     *
     * @param ToolRun $run The tool, paused at its first report.
     *
     * @return void
     *
     * @throws OutputWriteFailedException If the output stream fails. The tool is stopped then.
     */
    public function sendProgress(ToolRun $run): void
    {
        try {
            while (!$run->hasEnded()) {
                foreach ($run->next() as $message) {
                    $encoded = $message instanceof Response
                        ? $this->encodeResponse($message, JSON_UNESCAPED_SLASHES)
                        : $this->encodeNotification($message, JSON_UNESCAPED_SLASHES);
                    if ($encoded !== null) {
                        $this->writeLine($encoded);
                    }
                }
            }
        } catch (OutputWriteFailedException $exception) {
            $run->cancel();

            throw $exception;
        }
    }

    /**
     * @inheritDoc
     */
    public function cancel(int|string $requestId): void
    {
        foreach ($this->subscriptions as $key => $subscription) {
            if ($subscription->id() === $requestId) {
                $subscription->cancel();
                unset($this->subscriptions[$key]);
                $this->log('Subscription cancelled by the client');
            }
        }
    }

    /**
     * Sends the notifications of the open subscriptions as they come, until there is input
     * to read. Returns at once if there are no subscriptions.
     *
     * @return void
     *
     * @throws OutputWriteFailedException If the output stream fails.
     */
    private function sendNotificationsUntilInput(): void
    {
        do {
            $waitMs = null;
            foreach ($this->subscriptions as $key => $subscription) {
                $this->sendMessages($subscription);
                if ($subscription->hasEnded()) {
                    unset($this->subscriptions[$key]);
                } else {
                    $waitMs = min($waitMs ?? PHP_INT_MAX, $subscription->pollIntervalMs);
                }
            }
        } while ($waitMs !== null && !$this->hasInput($waitMs));
    }

    /**
     * Waits for input. Input that cannot be waited for counts as present, so that the
     * caller goes on to read it, which waits as well.
     *
     * @param int $waitMs How long to wait at most.
     *
     * @return bool Whether there is something to read, which includes the end of the input.
     */
    private function hasInput(int $waitMs): bool
    {
        $read = [$this->input];
        $none = null;
        try {
            // Suppressed: it warns about a stream that cannot be waited for, and about a signal.
            $ready = @stream_select($read, $none, $none, intdiv($waitMs, 1000), $waitMs % 1000 * 1000);
            if ($ready === false) {
                // A signal ended the wait: look again, so that this is not taken for input.
                $read = [$this->input];
                $ready = @stream_select($read, $none, $none, 0, 0);
            }

            return $ready !== 0;
        } catch (\ValueError) {
            return true;
        }
    }

    /**
     * Sends what a subscription has to send now. If the server ended it, the closing
     * response is followed by "notifications/cancelled", which on stdio stands for closing
     * the stream.
     *
     * @param Subscription $subscription The subscription to send the messages of.
     *
     * @return void
     *
     * @throws OutputWriteFailedException If the output stream fails.
     */
    private function sendMessages(Subscription $subscription): void
    {
        foreach ($subscription->next() as $message) {
            $this->sendMessage($message, $subscription->id());
        }
    }

    /**
     * Sends one message of a subscription (see {@see self::sendMessages()}).
     *
     * @param Notification|Response $message The message to send.
     * @param int|string $subscriptionId The subscription it belongs to.
     *
     * @return void
     *
     * @throws OutputWriteFailedException If the output stream fails.
     */
    private function sendMessage(Notification|Response $message, int|string $subscriptionId): void
    {
        if ($message instanceof Response) {
            $this->write($message);
            $message = Notification::cancelled($subscriptionId)->withSubscriptionId($subscriptionId);
        }

        $encoded = $this->encodeNotification($message, JSON_UNESCAPED_SLASHES);
        if ($encoded !== null) {
            $this->writeLine($encoded);
        }
    }

    /**
     * Ends every open subscription because the server is about to stop. The client closed
     * the input, and may be gone already, so failing to tell it is not an error.
     *
     * @return void
     */
    private function endSubscriptions(): void
    {
        $subscriptions = $this->subscriptions;
        $this->subscriptions = [];
        foreach ($subscriptions as $subscription) {
            $response = $subscription->end();
            if ($response === null) {
                continue;
            }
            try {
                $this->sendMessage($response, $subscription->id());
            } catch (OutputWriteFailedException) {
                // Logged by writeLine(). The others still have to be ended.
            }
        }
    }

    /**
     * Encodes the JSON-RPC response and writes it, followed by a newline, to the output
     * stream, so it is correctly delimited from whichever response is written next. Always
     * a plain "\n", not the platform-dependent `PHP_EOL` ("\r\n" on Windows): the delimiter
     * is part of the wire format every client parses, not platform-dependent local output.
     *
     * @param BatchResponse|Response $response The response that must be sent to the output
     *
     * @return int Bytes, written to output
     *
     * @throws OutputWriteFailedException When the output stream is invalid, the response cannot be encoded, or the write fails.
     */
    public function write(Response|BatchResponse $response): int
    {
        return $this->writeLine($this->encodeResponse($response, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Writes one message, followed by a newline, to the output stream.
     *
     * @param string $message The encoded message.
     *
     * @return int Bytes, written to output
     *
     * @throws OutputWriteFailedException When the output stream is invalid, or the write fails.
     */
    private function writeLine(string $message): int
    {
        if (!is_resource($this->output)) {
            $error = 'Output stream is invalid';
            $this->log($error, LogLevel::ERROR, []);

            throw new OutputWriteFailedException($error);
        }

        $bytes = fwrite($this->output, $message . "\n");
        if ($bytes === false) {
            $error = 'Cannot write to output stream';
            $this->log($error, LogLevel::ERROR, []);
            // Nothing can be sent for them any more.
            foreach ($this->subscriptions as $subscription) {
                $subscription->cancel();
            }
            $this->subscriptions = [];

            throw new OutputWriteFailedException($error);
        }

        $this->log(sprintf('Successfully write %d bytes', $bytes));

        return $bytes;
    }
}
