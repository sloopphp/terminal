<?php

declare(strict_types=1);

namespace Sloop\Terminal;

use InvalidArgumentException;

/**
 * A piece of text with the styles to show it in.
 */
final readonly class Text
{
    /**
     * Styles to show the text in.
     *
     * @var list<Style>
     */
    public array $styles;

    /**
     * Create a piece of styled text.
     *
     * @param  string                   $text      Text to show
     * @param  Style                    ...$styles Styles to show it in, with at most one color
     * @throws InvalidArgumentException If more than one color is given
     */
    public function __construct(public string $text, Style ...$styles)
    {
        $colors = [];
        foreach ($styles as $style) {
            if ($style->isColor()) {
                $colors[] = $style->name;
            }
        }
        if (\count($colors) > 1) {
            throw new InvalidArgumentException('A text can have only one color, got ' . implode(', ', $colors) . '.');
        }

        $this->styles = array_values($styles);
    }
}
