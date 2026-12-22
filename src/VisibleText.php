<?php

declare(strict_types=1);

namespace Sloop\Terminal;

use RuntimeException;

/**
 * Turns the characters a terminal would act on into a visible notation.
 *
 * Control characters, line and paragraph separators, format characters,
 * characters Unicode has not assigned and bytes that are not UTF-8 are written
 * as `\e`, `\x9B` or `\u{202E}` instead of being sent to the terminal, so text
 * from outside cannot clear the screen, move the cursor or change the order in
 * which characters are shown.
 *
 * @internal Used by Output.
 */
final class VisibleText
{
    /**
     * A byte that is not part of a valid UTF-8 character. The valid ones are skipped.
     *
     * @var string
     */
    private const string INVALID_BYTE = '/(?:[\x00-\x7F]++'
        . '|[\xC2-\xDF][\x80-\xBF]'
        . '|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
        . '|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}'
        . ')(*SKIP)(*FAIL)|[\x80-\xFF]/';

    /**
     * Character class contents: the format characters that text needs to be shown correctly.
     *
     * ZERO WIDTH NON-JOINER and ZERO WIDTH JOINER, and the marks written before
     * a number or word in Arabic, Syriac and Kaithi (Prepended_Concatenation_Mark).
     *
     * @var string
     */
    private const string ALLOWED_FORMAT =
        '\x{200C}\x{200D}\x{0600}-\x{0605}\x{06DD}\x{070F}\x{0890}\x{0891}\x{08E2}\x{110BD}\x{110CD}';

    /**
     * Character class contents: the kinds of characters shown as they are.
     *
     * Letters, marks, numbers, punctuation, symbols, spaces and private use.
     * What is left is controls, format characters, line and paragraph
     * separators and the characters this PCRE does not know, which a later
     * version of Unicode can make format characters.
     *
     * @var string
     */
    private const string SHOWN = '\p{L}\p{M}\p{N}\p{P}\p{S}\p{Zs}\p{Co}';

    /**
     * Character class contents: letters that show nothing, HANGUL FILLER and its halfwidth form.
     *
     * The fillers U+115F and U+1160 are not among them: they stand for a missing letter of an old Hangul syllable.
     *
     * @var string
     */
    private const string FILLERS = '\x{3164}\x{FFA0}';

    /**
     * A character to write in the visible notation when the text takes one line.
     *
     * @var string
     */
    private const string ESCAPED_ON_ONE_LINE = '/[^' . self::SHOWN . self::ALLOWED_FORMAT . ']|[' . self::FILLERS . ']/u';

    /**
     * A character to write in the visible notation when line feeds and tabs work as such.
     *
     * @var string
     */
    private const string ESCAPED_ON_LINES = '/[^\n\t' . self::SHOWN . self::ALLOWED_FORMAT . ']|[' . self::FILLERS . ']/u';

    /**
     * Write every character a terminal would act on in the visible notation, line feeds and tabs included.
     *
     * @param  string           $text Text to show on one line
     * @return string           Valid UTF-8
     * @throws RuntimeException If PCRE fails on the text
     */
    public static function singleLine(string $text): string
    {
        return self::escape($text, self::ESCAPED_ON_ONE_LINE);
    }

    /**
     * Write every character a terminal would act on in the visible notation, except line feeds and tabs.
     *
     * @param  string           $text Text that may span lines
     * @return string           Valid UTF-8
     * @throws RuntimeException If PCRE fails on the text
     */
    public static function multiLine(string $text): string
    {
        return self::escape($text, self::ESCAPED_ON_LINES);
    }

    /**
     * Write the invalid bytes and the characters that are not shown as they are in the visible notation.
     *
     * @param  string           $text    Text to show
     * @param  string           $escaped Pattern of the characters to write in the visible notation
     * @return string           Valid UTF-8
     * @throws RuntimeException If PCRE fails on the text
     */
    private static function escape(string $text, string $escaped): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = self::replace(
                self::INVALID_BYTE,
                static fn (array $match): string => self::byte($match[0]),
                $text,
            );
        }

        return self::replace(
            $escaped,
            static fn (array $match): string => self::character($match[0]),
            $text,
        );
    }

    /**
     * Replace every match, and fail rather than lose the text when PCRE does.
     *
     * @param  string                          $pattern  Pattern to look for
     * @param  callable(array<string>): string $callback Gives the replacement of a match
     * @param  string                          $text     Text to search
     * @return string
     * @throws RuntimeException                If PCRE fails on the text
     */
    private static function replace(string $pattern, callable $callback, string $text): string
    {
        return preg_replace_callback($pattern, $callback, $text)
            ?? throw new RuntimeException('Could not check the text for control characters: ' . preg_last_error_msg() . '.');
    }

    /**
     * The visible notation of a character.
     *
     * @param  string $character One valid UTF-8 character
     * @return string
     */
    private static function character(string $character): string
    {
        return match ($character) {
            "\n"    => '\n',
            "\r"    => '\r',
            "\t"    => '\t',
            "\e"    => '\e',
            default => \strlen($character) === 1
                ? self::byte($character)
                : \sprintf('\u{%X}', mb_ord($character, 'UTF-8')),
        };
    }

    /**
     * The visible notation of a byte.
     *
     * @param  string $byte One byte
     * @return string
     */
    private static function byte(string $byte): string
    {
        return '\x' . strtoupper(bin2hex($byte));
    }
}
