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
     * The most bytes handed to the stream at once.
     *
     * @var int
     */
    private const int PIECE = 65_536;

    /**
     * Write all the bytes, waiting while a non-blocking stream is full.
     *
     * A signal that arrives meanwhile does not end the writing.
     *
     * @param  resource       $stream Stream to write to
     * @param  string         $bytes  Bytes to write
     * @return void
     * @throws TypeError      If the stream has been closed
     * @throws WriteException If the stream does not take them
     */
    public static function write($stream, string $bytes): void
    {
        // An error raised elsewhere comes from the code of a user-defined stream, which may well have
        // written the bytes. It goes where it would have gone without this handler.
        $previous = get_error_handler();
        set_error_handler(
            static fn (int $level, string $message, string $file, int $line): bool => $file === __FILE__
                ? self::handleError($message)
                : $previous !== null && $previous($level, $message, $file, $line) !== false,
        );

        try {
            $offset = 0;
            $failed = false;
            while ($offset < \strlen($bytes)) {
                // In pieces: copying all that is left each time would take time that grows with the square of the length.
                $written = fwrite($stream, substr($bytes, $offset, self::PIECE));
                if ($written === false && $failed) {
                    throw new WriteException('Could not write to the output.');
                }
                // fwrite() does not say so when a signal ended it (EINTR). A stream that can be written to
                // again takes something the next time, so only a second failure in a row is a real one.
                $failed  = $written === false;
                $offset += (int) $written;
                if ((int) $written === 0) {
                    self::waitUntilWritable($stream);
                }
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Turn an error of fwrite() or stream_select() into an exception.
     *
     * @param  string         $message Message of the error
     * @return bool           True: the error only means that a signal ended the wait
     * @throws WriteException If the error means that the stream does not take the bytes
     */
    public static function handleError(string $message): bool
    {
        // The number of EINTR.
        if (str_contains($message, 'Unable to select [4]: ')) {
            return true;
        }

        throw new WriteException('Could not write to the output: ' . $message);
    }

    /**
     * Wait until the stream takes bytes again, however many signals arrive.
     *
     * @param  resource       $stream Stream to wait for
     * @return void
     * @throws WriteException If the stream cannot be waited for
     */
    private static function waitUntilWritable($stream): void
    {
        try {
            do {
                $read   = null;
                $write  = [$stream];
                $except = null;
                $ready  = stream_select($read, $write, $except, null);
            } while ($ready === false);
        } catch (ValueError $error) {
            // A stream without a descriptor, such as one of a user-defined wrapper.
            throw new WriteException('Could not write to the output: it took nothing and cannot be waited for.', previous: $error);
        }
    }
}
