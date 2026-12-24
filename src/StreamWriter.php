<?php

declare(strict_types=1);

namespace Sloop\Terminal;

use TypeError;
use ValueError;

/**
 * Writes to a stream until it has taken everything.
 *
 * An error raised by fwrite() means that the write failed, whatever fwrite()
 * returns: for a TLS connection that is gone, it returns 0, the same as for a
 * stream that is full.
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
     * Why the last write or wait failed, or null if it did not or PHP did not say.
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
     * With a filter, PHP reports the bytes the filter took, not those the stream took,
     * so the rest is lost without an exception when the stream takes only a part.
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
            // A signal ended the write to a socket if the reason is EINTR (4). Other streams give no reason then.
            // Only the end is read: with error_include_args, PHP puts the bytes to write before it.
            if ($writer->reason !== null && !str_contains(array_last(explode('): ', $writer->reason)), ' failed with errno=4 ')) {
                throw self::failure($writer->reason);
            }
            if ($written !== false && $written > 0) {
                $offset += $written;
                $failed  = false;
                continue;
            }
            // The next write to a stream that is ready takes something, so a second failure in a row is a real one.
            $refused = self::isRefusal($written, $writer->userDefined);
            if ($refused && $failed) {
                throw self::failure($writer->reason);
            }
            if ($writer->waitUntilWritable($stream)) {
                $failed = $refused;
            }
        }
    }

    /**
     * Tell whether a write that took nothing counts as a failure.
     *
     * Another process can fill a pipe first, so 0 is none, except for a user-defined
     * stream: one that says it is ready and takes nothing would be asked forever.
     *
     * @param  int|false $written     What fwrite() returned
     * @param  bool      $userDefined Whether the stream is a user-defined one
     * @return bool      True if a second one in a row ends the writing
     */
    public static function isRefusal(int|false $written, bool $userDefined): bool
    {
        return $written === false || $userDefined;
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
     * Give the reason that PHP leaves out: for TLS, it raises no error when the time limit passes.
     *
     * @param  array<string, mixed> $metaData What stream_get_meta_data() returned. For php://temp, it has no 'timed_out'
     * @return string|null          Reason, or null if the limit has not passed
     */
    public static function reasonOfLimit(array $metaData): ?string
    {
        return ($metaData['timed_out'] ?? false) === true ? 'the time limit of the stream has passed.' : null;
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
        // What stream_write() raises belongs to the application, so it goes where it always goes.
        if ($this->userDefined) {
            return fwrite($stream, $bytes);
        }

        set_error_handler($this->keepReason(...));
        try {
            $written = fwrite($stream, $bytes);
            if ($written === false) {
                $this->reason ??= self::reasonOfLimit(stream_get_meta_data($stream));
            }

            return $written;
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
        $read   = null;
        $write  = [$stream];
        $except = null;

        set_error_handler($this->keepReason(...));
        try {
            $ready = stream_select($read, $write, $except, null);
        } catch (ValueError $error) {
            // The application threw it: PHP wraps what comes from stream_cast(), but not from a signal handler.
            $thrown = $error->getFile() === __FILE__ ? $error->getPrevious() : $error;
            if ($thrown !== null) {
                throw $thrown;
            }
            // PHP cannot wait for the stream: one with a filter, or a user-defined one.
            throw self::failure('it took nothing and cannot be waited for.');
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
     * @return bool   False for an error of other PHP code, such as a user-defined filter, which PHP then reports as if no handler were set
     */
    private function keepReason(int $level, string $message, string $file): bool
    {
        if ($file !== __FILE__) {
            return false;
        }
        $this->reason = $message;

        return true;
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
