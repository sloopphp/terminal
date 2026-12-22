<?php

declare(strict_types=1);

namespace Sloop\Terminal;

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
     * @throws WriteException If the stream does not take them
     */
    public static function write($stream, string $bytes): void
    {
        set_error_handler(
            static fn (int $level, string $message): never => throw new WriteException('Could not write to the output: ' . $message),
            E_NOTICE | E_WARNING,
        );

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
     * Wait until the stream takes bytes again.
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
