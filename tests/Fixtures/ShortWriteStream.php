<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests\Fixtures;

final class ShortWriteStream
{
    public static string $written = '';

    /** @var resource|null */
    public static $copy;

    /** @var resource|null */
    public $context;

    private int $limit = 0;

    public function stream_open(string $path): bool
    {
        $this->limit = (int) substr($path, \strlen('short://'));

        return true;
    }

    public function stream_write(string $data): int|false
    {
        if ($this->limit < 0) {
            return false;
        }

        $taken          = substr($data, 0, $this->limit);
        self::$written .= $taken;
        if (self::$copy !== null) {
            fwrite(self::$copy, $taken);
        }

        return \strlen($taken);
    }
}
