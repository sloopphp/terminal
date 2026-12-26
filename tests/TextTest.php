<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sloop\Terminal\Style;
use Sloop\Terminal\Text;

final class TextTest extends TestCase
{
    public function testKeepsTheTextAndTheStylesInOrder(): void
    {
        $text = new Text('done', Style::Underline, Style::Green, Style::Bold);

        $this->assertSame('done', $text->text);
        $this->assertSame([Style::Underline, Style::Green, Style::Bold], $text->styles);
    }

    public function testKeepsNamedStylesAsAList(): void
    {
        $this->assertSame([Style::Red], new Text('x', color: Style::Red)->styles);
    }

    public function testRefusesTwoColors(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('A text can have only one color, got Red, Green.'));

        new Text('x', Style::Red, Style::Bold, Style::Green);
    }
}
