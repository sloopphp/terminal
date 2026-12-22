<?php

declare(strict_types=1);

namespace Sloop\Terminal;

use TypeError;
use ValueError;

/**
 * Writes to a stream until it has taken everything.
 *
 * What fwrite() returns decides whether a write failed. The error PHP raises
 * with it only gives the reason, so nothing depends on its wording.
 *
 * @internal Used by Output.
 */
final class StreamWriter
{
    /**
     * The most bytes handed to the stream at once.
     *
     * @var int
     */
    private const int PIECE = 65_536;

    /**
     * Message of the last error raised while writing or waiting, or null without one.
     *
     * @var string|null
     */
    private ?string $reason = null;

    /**
     * Whether the code of a user-defined stream runs inside fwrite().
     *
     * @var bool
     */
    private readonly bool $userDefined;

    /**
     * Create the writer for one call of write().
     *
     * @param  resource  $stream Stream to write to
     * @throws TypeError If the stream has been closed
     */
    private function __construct($stream)
    {
        // It asks a user-defined stream for its end, and PHP warns about one that has no stream_eof().
        set_error_handler($this->keepReason(...));
        try {
            $this->userDefined = stream_get_meta_data($stream)['stream_type'] === 'user-space';
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Write all the bytes, waiting while a non-blocking stream is full.
     *
     * A signal that arrives meanwhile does not end the writing, unless PHP cannot
     * wait for the stream: one with a filter, or a user-defined one without stream_cast().
     *
     * @param  resource       $stream Stream to write to
     * @param  string         $bytes  Bytes to write
     * @return void
     * @throws TypeError      If the stream has been closed
     * @throws WriteException If the stream does not take them
     */
    public static function write($stream, string $bytes): void
    {
        $writer = new self($stream);
        $offset = 0;
        $failed = false;
        while ($offset < \strlen($bytes)) {
            // In pieces: copying all that is left each time would take time that grows with the square of the length.
            $written = $writer->tryToWrite($stream, substr($bytes, $offset, self::PIECE));
            if ($written === false && $failed) {
                throw self::failure($writer->reason);
            }
            if ($written !== false && $written > 0) {
                $offset += $written;
                $failed  = false;
                continue;
            }
            // A signal can end a write before the stream has taken anything, which looks like a failure.
            // The next write to a stream that is ready takes something, so a second failure is a real one.
            $failed = $writer->waitUntilWritable($stream) && $written === false;
        }
    }

    /**
     * Tell a stream that is ready from a wait that a signal ended.
     *
     * @param  int|false      $ready  What stream_select() returned
     * @param  string|null    $reason Message of the error it raised, or null without one
     * @return bool           False if a signal ended the wait
     * @throws WriteException If the wait failed for another reason
     */
    public static function isReady(int|false $ready, ?string $reason): bool
    {
        if ($ready !== false) {
            return true;
        }
        // The number of EINTR.
        if ($reason !== null && str_contains($reason, 'Unable to select [4]: ')) {
            return false;
        }

        throw self::failure($reason);
    }

    /**
     * Write once.
     *
     * @param  resource  $stream Stream to write to
     * @param  string    $bytes  Bytes to write
     * @return int|false Number of bytes the stream took, or false if the write failed
     */
    private function tryToWrite($stream, string $bytes): int|false
    {
        $this->reason = null;
        // The errors of a user-defined stream belong to the application, so they go where they always go.
        if ($this->userDefined) {
            return fwrite($stream, $bytes);
        }

        set_error_handler($this->keepReason(...));
        try {
            return fwrite($stream, $bytes);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Wait until the stream takes bytes again or a signal arrives.
     *
     * @param  resource       $stream Stream to wait for
     * @return bool           False if a signal ended the wait
     * @throws WriteException If the stream cannot be waited for
     */
    private function waitUntilWritable($stream): bool
    {
        $failure = self::failure($this->reason ?? 'it took nothing and cannot be waited for.');
        $read    = null;
        $write   = [$stream];
        $except  = null;

        set_error_handler($this->keepReason(...));
        try {
            $ready = stream_select($read, $write, $except, null);
        } catch (ValueError) {
            // PHP cannot wait for the stream: one with a filter, or a user-defined one.
            throw $failure;
        } finally {
            restore_error_handler();
        }

        return self::isReady($ready, $this->reason);
    }

    /**
     * Keep the message of an error for the exception.
     *
     * @param  int    $level   Level of the error
     * @param  string $message Message of the error
     * @param  string $file    File the error was raised in
     * @return bool   False for an error of other code, such as a filter, which PHP then reports as usual
     */
    private function keepReason(int $level, string $message, string $file): bool
    {
        $this->reason = $message;

        return $file === __FILE__;
    }

    /**
     * Create the exception for a failed write.
     *
     * @param  string|null    $reason Why it failed, or null if PHP did not say
     * @return WriteException Exception to throw
     */
    private static function failure(?string $reason): WriteException
    {
        return new WriteException('Could not write to the output' . ($reason === null ? '.' : ': ' . $reason));
    }
}
