<?php

declare(strict_types=1);

namespace Sloop\Terminal;

/**
 * Styles a Text can carry.
 *
 * The value of each case is its SGR parameter, the number in the escape
 * sequence that switches the style on.
 */
enum Style: int
{
    case Bold      = 1;
    case Underline = 4;
    case Black     = 30;
    case Red       = 31;
    case Green     = 32;
    case Yellow    = 33;
    case Blue      = 34;
    case Magenta   = 35;
    case Cyan      = 36;
    case White     = 37;

    /**
     * Whether the style is a text color, of which a Text can carry only one.
     *
     * @return bool
     */
    public function isColor(): bool
    {
        return $this !== self::Bold && $this !== self::Underline;
    }
}
