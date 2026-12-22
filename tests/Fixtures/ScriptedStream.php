<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests\Fixtures;

/**
 * A stream that can be waited for and answers each write with the next result.
 */
final class ScriptedStream
{
    /** @var list<int|false> */
    public static array $results = [];

    public static string $error = '';

    /** @var resource|null */
    public $context;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_write(): int|false
    {
        return array_shift(self::$results) ?? false;
    }

    /**
     * @return resource
     */
    public function stream_cast()
    {
        if (self::$error !== '') {
            trigger_error(self::$error);
        }

        return STDERR;
    }
}
