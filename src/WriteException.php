<?php

declare(strict_types=1);

namespace Sloop\Terminal;

use RuntimeException;

/**
 * Thrown when the output stream does not take what is written to it.
 *
 * A closed pipe (`command | head`) and a full disk both end up here.
 */
final class WriteException extends RuntimeException
{
}
