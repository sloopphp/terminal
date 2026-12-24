<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests\Fixtures;

use Throwable;

// A stream that can be waited for and answers each write with the next result.
final class ScriptedStream
{
    /** @var list<int|false> */
    public static array $results = [];

    public static string $error = '';

    public static ?Throwable $exception = null;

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
        if (self::$exception !== null) {
            throw self::$exception;
        }
        if (self::$error !== '') {
            trigger_error(self::$error);
        }

        return STDERR;
    }
}
