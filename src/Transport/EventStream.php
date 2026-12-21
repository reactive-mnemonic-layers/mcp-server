<?php

namespace Alcedo\Rml\McpServer\Transport;

use Alcedo\Rml\JsonRpc\DTO\Response;
use Alcedo\Rml\McpServer\Model\Notification;
use Alcedo\Rml\McpServer\Progress\ToolRun;
use Alcedo\Rml\McpServer\Subscription\Subscription;
use Psr\Http\Message\StreamInterface;

/**
 * The body of an HTTP response that carries a subscription, or a tool that reports progress, as
 * Server-Sent Events. Reading it produces the events: {@see self::read()} returns what there is
 * to send, and waits while there is nothing. A tool runs during that time. The stream ends when
 * the subscription or the tool does.
 *
 * Whoever emits the response must therefore pass on every chunk at once (read, echo,
 * flush) instead of reading the whole body first, which only returns at the end.
 *
 * Closing the stream cancels the subscription or stops the tool, as does a client that
 * disconnects. PHP notices a disconnected client only when it sends something, which the
 * keep-alive comments of a subscription make sure of in quiet periods.
 */
final class EventStream implements StreamInterface
{
    /**
     * @var string What is produced but not read yet.
     */
    private string $buffer = '';

    /**
     * @var int The number of bytes read so far.
     */
    private int $position = 0;

    /**
     * @var int The time something was last produced at, in nanoseconds.
     */
    private int $lastSentAt;

    /**
     * @param Subscription|ToolRun $source What gives the messages: an open subscription, or a
     *                                     tool that reports progress.
     * @param \Closure(Notification|Response): ?string $encode Encodes a message as JSON, or
     *                                                         returns null to leave it out.
     * @param int $keepAliveMs After how long without an event a comment is sent.
     */
    public function __construct(
        private readonly Subscription|ToolRun $source,
        private readonly \Closure $encode,
        private readonly int $keepAliveMs
    ) {
        $this->lastSentAt = hrtime(true);
    }

    /**
     * Returns the next bytes, at most $length, waiting for some if there are none. Empty
     * only at the end of the stream.
     *
     * @param int $length The most bytes to return.
     *
     * @return string
     */
    public function read(int $length): string
    {
        while ($this->buffer === '' && !$this->source->hasEnded()) {
            if (connection_aborted()) {
                $this->close();
                break;
            }
            $this->produce();
        }

        $chunk = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, strlen($chunk));
        $this->position += strlen($chunk);

        return $chunk;
    }

    /**
     * Fills the buffer with the pending messages or a keep-alive comment, or waits for a
     * moment if neither is due.
     *
     * @return void
     */
    private function produce(): void
    {
        foreach ($this->source->next() as $message) {
            $json = ($this->encode)($message);
            if ($json !== null) {
                $this->buffer .= 'data: ' . $json . "\n\n";
            }
        }

        if ($this->source instanceof ToolRun) {
            // It gives a message whenever it can go on, so there is nothing to wait for.
            return;
        }

        $idleMs = intdiv(hrtime(true) - $this->lastSentAt, 1_000_000);
        if ($this->buffer === '' && $idleMs >= $this->keepAliveMs) {
            $this->buffer = ":\n\n";
        }
        if ($this->buffer !== '') {
            $this->lastSentAt = hrtime(true);
        } elseif (!$this->source->hasEnded()) {
            usleep(1000 * min($this->source->pollIntervalMs, $this->keepAliveMs - $idleMs));
        }
    }

    /**
     * @return bool Whether everything was read and the subscription has ended.
     */
    public function eof(): bool
    {
        return $this->buffer === '' && $this->source->hasEnded();
    }

    /**
     * Whoever emits the response may give up without closing the stream. A paused tool would then
     * hold its locks and transactions for as long as the process runs.
     */
    public function __destruct()
    {
        $this->close();
    }

    /**
     * Cancels the subscription or stops the tool, and drops what was not read yet.
     *
     * @return void
     */
    public function close(): void
    {
        $this->buffer = '';
        $this->source->cancel();
    }

    /**
     * Closes the stream; there is no underlying resource to return.
     *
     * @return null
     */
    public function detach()
    {
        $this->close();

        return null;
    }

    /**
     * Reads until the end, which a subscription may never reach.
     *
     * @return string
     */
    public function getContents(): string
    {
        $contents = '';
        while (!$this->eof()) {
            $contents .= $this->read(8192);
        }

        return $contents;
    }

    /**
     * Reads until the end, which a subscription may never reach.
     *
     * @return string
     */
    public function __toString(): string
    {
        return $this->getContents();
    }

    /**
     * @return null The size is not known in advance.
     */
    public function getSize(): ?int
    {
        return null;
    }

    /**
     * @return int The number of bytes read so far.
     */
    public function tell(): int
    {
        return $this->position;
    }

    /**
     * @return bool Always false.
     */
    public function isSeekable(): bool
    {
        return false;
    }

    /**
     * @param int $offset Not used.
     * @param int $whence Not used.
     *
     * @return void
     *
     * @throws \RuntimeException Always: the events are gone once read.
     */
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new \RuntimeException('An event stream is not seekable');
    }

    /**
     * @return void
     *
     * @throws \RuntimeException Always: the events are gone once read.
     */
    public function rewind(): void
    {
        $this->seek(0);
    }

    /**
     * @return bool Always false.
     */
    public function isWritable(): bool
    {
        return false;
    }

    /**
     * @param string $string Not used.
     *
     * @return int
     *
     * @throws \RuntimeException Always: the events only come from the source.
     */
    public function write(string $string): int
    {
        throw new \RuntimeException('An event stream is not writable');
    }

    /**
     * @return bool Always true.
     */
    public function isReadable(): bool
    {
        return true;
    }

    /**
     * @param string|null $key The entry to return, or null for all.
     *
     * @return array|null There is no metadata.
     */
    public function getMetadata(?string $key = null): ?array
    {
        return $key === null ? [] : null;
    }
}
