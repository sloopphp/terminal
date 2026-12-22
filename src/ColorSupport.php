<?php

declare(strict_types=1);

namespace Sloop\Terminal;

/**
 * Decides whether to color what is written to a stream.
 *
 * @internal Used by Output.
 */
final class ColorSupport
{
    /**
     * Whether the stream is a terminal that shows colors and the user has not turned them off.
     *
     * @param  resource $stream Stream to write to
     * @return bool
     */
    public static function of($stream): bool
    {
        return self::decide(
            getenv('NO_COLOR'),
            stream_isatty($stream),
            getenv('TERM'),
            // The function exists only on Windows. PHP turns the support on for STDOUT and STDERR when it starts.
            !\function_exists('sapi_windows_vt100_support') || sapi_windows_vt100_support($stream),
        );
    }

    /**
     * Whether to color, from what is known about the environment.
     *
     * @param  string|false $noColor        Value of NO_COLOR, false when it is not set
     * @param  bool         $isTerminal     Whether the stream is a terminal
     * @param  string|false $term           Value of TERM, false when it is not set
     * @param  bool         $readsSequences Whether the terminal interprets escape sequences
     * @return bool
     */
    public static function decide(string|false $noColor, bool $isTerminal, string|false $term, bool $readsSequences): bool
    {
        // https://no-color.org: any value but the empty string turns colors off, "0" included.
        if ($noColor !== false && $noColor !== '') {
            return false;
        }

        return $isTerminal && $term !== 'dumb' && $readsSequences;
    }
}
