<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests\Fixtures;

use RuntimeException;

/**
 * A stream that refuses every write and says why.
 *
 * Not a file: Infection replaces the file:// wrapper, so an error on a file is
 * raised in its code there, and the test would fail whatever the mutant is.
 */
final class ShutSocket
{
    /**
     * @return resource
     */
    public static function open()
    {
        $pair = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if ($pair === false || !stream_socket_shutdown($pair[0], STREAM_SHUT_WR)) {
            throw new RuntimeException('Could not make the socket.');
        }

        return $pair[0];
    }
}
