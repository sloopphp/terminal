<?php

declare(strict_types=1);

namespace Sloop\Terminal;

use TypeError;
use ValueError;

/**
 * Writes to a stream until it has taken everything.
 *
 * @internal Used by Output.
 */
final class StreamWriter
{
    /**
     * Write all the bytes, waiting while a non-blocking stream is full.
     *
     * @param  resource       $stream Stream to write to
     * @param  string         $bytes  Bytes to write
     * @return void
     * @throws TypeError      If the stream has been closed
     * @throws WriteException If the stream does not take them
     */
    public static function write($stream, string $bytes): void
    {
        set_error_handler(self::handleError(...), E_NOTICE | E_WARNING);

        try {
            while ($bytes !== '') {
                $written = fwrite($stream, $bytes);
                if ($written === false) {
                    throw new WriteException('Could not write to the output.');
                }
                if ($written === 0) {
                    self::waitUntilWritable($stream);
                }
                $bytes = substr($bytes, $written);
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Turn an error raised while writing into an exception.
     *
     * @param  int            $level   Level of the error
     * @param  string         $message Message of the error
     * @return bool           Whether the error is dealt with; false leaves it to PHP
     * @throws WriteException If the error means that the stream does not take the bytes
     */
    public static function handleError(int $level, string $message): bool
    {
        // Raised by the code of a user-defined stream, which may well have written the bytes.
        if (!str_starts_with($message, 'fwrite(): ') && !str_starts_with($message, 'stream_select(): ')) {
            return false;
        }
        // A signal ended the wait (EINTR); the caller writes again, and waits again if the stream is still full.
        if (str_starts_with($message, 'stream_select(): Unable to select [4]')) {
            return true;
        }

        throw new WriteException('Could not write to the output: ' . $message);
    }

    /**
     * Wait until the stream takes bytes again, or a signal arrives.
     *
     * @param  resource       $stream Stream to wait for
     * @return void
     * @throws WriteException If the stream cannot be waited for
     */
    private static function waitUntilWritable($stream): void
    {
        $read   = null;
        $write  = [$stream];
        $except = null;
        try {
            stream_select($read, $write, $except, null);
        } catch (ValueError $error) {
            // A stream without a descriptor, such as one of a user-defined wrapper.
            throw new WriteException('Could not write to the output: it took nothing and cannot be waited for.', previous: $error);
        }
    }
}
