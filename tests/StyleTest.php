<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests;

use PHPUnit\Framework\TestCase;
use Sloop\Terminal\Style;

final class StyleTest extends TestCase
{
    public function testEveryCaseButBoldAndUnderlineIsAColor(): void
    {
        $notColors = array_filter(Style::cases(), static fn (Style $style): bool => !$style->isColor());

        $this->assertSame([Style::Bold, Style::Underline], array_values($notColors));
    }
}
