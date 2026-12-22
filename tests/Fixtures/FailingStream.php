<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests\Fixtures;

final class FailingStream
{
    /** @var resource|null */
    public static $ready;

    /** @var resource|null */
    public $context;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_write(): false
    {
        return false;
    }

    /**
     * @return resource|false
     */
    public function stream_cast()
    {
        return self::$ready ?? false;
    }
}
