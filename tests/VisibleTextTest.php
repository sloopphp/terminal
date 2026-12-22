<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sloop\Terminal\VisibleText;

final class VisibleTextTest extends TestCase
{
    #[DataProvider('escapedTexts')]
    public function testWritesWhatATerminalActsOnInAVisibleNotation(string $text, string $expected): void
    {
        $this->assertSame($expected, VisibleText::singleLine($text));
        $this->assertSame($expected, VisibleText::multiLine($text));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function escapedTexts(): array
    {
        return [
            'clear the screen'            => ["a\e[2J", 'a\e[2J'],
            'window title'                => ["\e]0;x\x07", '\e]0;x\x07'],
            'C1 control as a character'   => ["a\u{9B}2J", 'a\u{9B}2J'],
            'C1 control as a byte'        => ["a\x9B2J", 'a\x9B2J'],
            'carriage return'             => ["FAILED\rOK", 'FAILED\rOK'],
            'backspace'                   => ["ab\x08", 'ab\x08'],
            'null'                        => ["a\0b", 'a\x00b'],
            'delete'                      => ["a\x7F", 'a\x7F'],
            'next line'                   => ["a\u{85}b", 'a\u{85}b'],
            'right-to-left override'      => ["a\u{202E}b", 'a\u{202E}b'],
            'right-to-left isolate'       => ["a\u{2067}b", 'a\u{2067}b'],
            'right-to-left mark'          => ["a\u{200F}b", 'a\u{200F}b'],
            'line separator'              => ["a\u{2028}b", 'a\u{2028}b'],
            'paragraph separator'         => ["a\u{2029}b", 'a\u{2029}b'],
            'zero width space'            => ["a\u{200B}b", 'a\u{200B}b'],
            'soft hyphen'                 => ["a\u{AD}b", 'a\u{AD}b'],
            'byte order mark'             => ["\u{FEFF}a", '\u{FEFF}a'],
            'letters that show nothing'   => ["a\u{3164}\u{FFA0}", 'a\u{3164}\u{FFA0}'],
            'unassigned character'        => ["a\u{2065}\u{FFF0}", 'a\u{2065}\u{FFF0}'],
            'tag character'               => ["a\u{E0065}", 'a\u{E0065}'],
            'overlong escape'             => ["\xC0\x9B[2J", '\xC0\x9B[2J'],
            'surrogate'                   => ["\xED\xA0\x80", '\xED\xA0\x80'],
            'beyond the last code point'  => ["\xF4\x90\x80\x80", '\xF4\x90\x80\x80'],
            'cut in the middle'           => ["日\xE6\x97", '日\xE6\x97'],
            'invalid byte among valid'    => ["é日\u{1F600}\u{10FFFD}\xFFé", "é日\u{1F600}\u{10FFFD}" . '\xFFé'],
            'control beside invalid byte' => ["\xFF\e[2J", '\xFF\e[2J'],
        ];
    }

    #[DataProvider('plainTexts')]
    public function testLeavesTextThatOnlyShowsAsItIs(string $text): void
    {
        $this->assertSame($text, VisibleText::singleLine($text));
        $this->assertSame($text, VisibleText::multiLine($text));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function plainTexts(): array
    {
        return [
            'empty'                      => [''],
            'class name'                 => ['App\Models\User'],
            'Japanese with a combining'  => ["日本語 か\u{3099}"],
            'zero width non-joiner'      => ["می\u{200C}خواهم"],
            'emoji joined with a joiner' => ["\u{1F468}\u{200D}\u{1F469}"],
            'emoji form'                 => ["\u{2764}\u{FE0F}"],
            'Arabic number sign'         => ["\u{0600}12\u{0605}\u{06DD}\u{070F}\u{0890}\u{0891}\u{08E2}"],
            'Kaithi number sign'         => ["\u{110BD}\u{110CD}"],
            'private use'                => ["\u{E0B0}"],
            'no-break space'             => ["a\u{A0}b"],
        ];
    }

    public function testOnlyMultiLineLeavesLineFeedsAndTabs(): void
    {
        $this->assertSame('a\nb\tc\r\n', VisibleText::singleLine("a\nb\tc\r\n"));
        $this->assertSame("a\nb\tc" . '\r' . "\n", VisibleText::multiLine("a\nb\tc\r\n"));
    }

    // A pattern keeps the JIT compiler it was first compiled with, so these two need a process that has not used it yet.

    #[RunInSeparateProcess]
    public function testHandlesLongTextWithoutTheJitCompiler(): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '100');
        $long = str_repeat('日', 1_000);

        $this->assertTrue(VisibleText::singleLine($long) === $long);
        $this->assertTrue(VisibleText::singleLine($long . "\xFF") === $long . '\xFF');
    }

    #[RunInSeparateProcess]
    public function testFailsRatherThanLosingTheTextWhenPcreFails(): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        $this->expectExceptionObject(
            new RuntimeException('Could not check the text for control characters: Backtrack limit exhausted.'),
        );

        VisibleText::singleLine("a\e");
    }
}
