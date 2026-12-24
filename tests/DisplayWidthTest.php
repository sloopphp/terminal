<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sloop\Terminal\DisplayWidth;

final class DisplayWidthTest extends TestCase
{
    #[DataProvider('widths')]
    public function testCountsTheColumns(string $text, int $expected): void
    {
        $this->assertSame($expected, DisplayWidth::of($text));
    }

    public function testCountsALongRunOfFlagsInTimeThatGrowsWithItsLength(): void
    {
        $start = hrtime(true);
        $this->assertSame(100_000, DisplayWidth::of(str_repeat("\u{1F1EF}", 100_000)));

        // About 0.1 s; looking back over the whole run for each flag takes about half a minute.
        $this->assertLessThan(5e9, hrtime(true) - $start);
    }

    public function testRefusesTextThatIsNotUtf8(): void
    {
        $this->expectExceptionObject(
            new RuntimeException('Could not split the text into characters: Malformed UTF-8 characters, possibly incorrectly encoded.'),
        );

        DisplayWidth::of("\xFF");
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function widths(): array
    {
        return [
            'empty'                                => ['', 0],
            'ASCII'                                => ['a ~', 3],
            'Latin with an accent'                 => ['é', 1],
            'combining accent'                     => ["e\u{301}", 1],
            'enclosing circle'                     => ["a\u{20DD}", 1],
            'wide'                                 => ['日本', 4],
            'fullwidth'                            => ['Ａ', 2],
            'mixed'                                => ['a日b', 4],
            'combining voiced sound mark'          => ["か\u{3099}", 2],
            'halfwidth katakana'                   => ['ｱ', 1],
            'halfwidth katakana with a voice mark' => ['ｶﾞ', 2],
            'ambiguous'                            => ['○', 1],
            'Thai with sara am'                    => ["\u{0E01}\u{0E33}", 2],
            'Hangul syllable'                      => ['한', 2],
            'Hangul in letters'                    => ["\u{1112}\u{1161}\u{11AB}", 2],
            'Arabic number sign'                   => ["\u{0600}\u{0661}", 2],
            'non-joiner between letters'           => ["a\u{200C}b", 2],
            'joiner between letters'               => ["a\u{200D}b", 2],
            'emoji'                                => ["\u{1F600}", 2],
            'emoji joined into one'                => ["\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}", 2],
            'emoji with a skin tone'               => ["\u{1F44D}\u{1F3FD}", 2],
            'narrow symbol with a skin tone'       => ["\u{261D}\u{1F3FD}", 2],
            'narrow symbols joined into one'       => ["\u{26D3}\u{200D}\u{2764}\u{200D}\u{2694}", 2],
            'symbol in text form'                  => ["\u{2764}", 1],
            'symbol in emoji form'                 => ["\u{2764}\u{FE0F}", 2],
            'keycap'                               => ["1\u{FE0F}\u{20E3}", 2],
            'emoji form asked of a letter'         => ["a\u{FE0F}", 1],
            'flag'                                 => ["\u{1F1EF}\u{1F1F5}", 2],
            'flag and half of one'                 => ["\u{1F1EF}\u{1F1F5}\u{1F1EF}", 3],
            'flag in emoji form'                   => ["\u{1F1EF}\u{1F1F5}\u{FE0F}", 2],
        ];
    }
}
