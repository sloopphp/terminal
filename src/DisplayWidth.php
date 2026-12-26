<?php

declare(strict_types=1);

namespace Sloop\Terminal;

use IntlChar;
use RuntimeException;

/**
 * Counts the columns a text takes up in a terminal.
 *
 * Follows East Asian Width (UAX #11): Wide and Fullwidth characters take two
 * columns, every other one takes one, Ambiguous ones included. Characters drawn
 * onto the one before them take none, and an emoji sequence takes two at most.
 * Terminals do not all agree on emoji sequences and on scripts whose letters
 * join, so the count can differ from what one of them shows.
 *
 * @internal Used by Output.
 */
final class DisplayWidth
{
    /**
     * ICU's number for the Emoji property, which IntlChar has no constant for.
     *
     * @var int
     */
    private const int PROPERTY_EMOJI = 57;

    /**
     * ICU's number for the Extended_Pictographic property, which IntlChar has no constant for.
     *
     * @var int
     */
    private const int PROPERTY_EXTENDED_PICTOGRAPHIC = 64;

    /**
     * VARIATION SELECTOR-16, which asks for the emoji form of the character before it.
     *
     * @var string
     */
    private const string EMOJI_FORM = "\u{FE0F}";

    /**
     * ZERO WIDTH NON-JOINER and ZERO WIDTH JOINER.
     *
     * The other format characters VisibleText lets through are signs drawn before a number or word.
     *
     * @var list<string>
     */
    private const array JOINERS = ["\u{200C}", "\u{200D}"];

    /**
     * The number of columns the text takes up.
     *
     * @param  string           $text Valid UTF-8 without control characters
     * @return int
     * @throws RuntimeException If the text is not valid UTF-8 or PCRE fails on it
     */
    public static function of(string $text): int
    {
        if (preg_match('/[^\x20-\x7E]/', $text) === 0) {
            return \strlen($text);
        }

        // A flag is a pair of regional indicators. \X alone looks back over all of them for each flag,
        // so a long run would take time that grows with the square of its length.
        if (preg_match_all('/[\x{1F1E6}-\x{1F1FF}]{2}|\X/u', $text, $clusters) === false) {
            throw new RuntimeException('Could not split the text into characters: ' . preg_last_error_msg() . '.');
        }

        $width = 0;
        foreach ($clusters[0] as $cluster) {
            $width += self::ofCluster($cluster);
        }

        return $width;
    }

    /**
     * The number of columns a grapheme cluster takes up.
     *
     * An emoji sequence is shown as one emoji, so it takes two columns at most.
     * In any other cluster each character takes its own columns: a halfwidth
     * katakana and its voiced sound mark are one cluster of two.
     *
     * @param  string $cluster One grapheme cluster
     * @return int
     */
    private static function ofCluster(string $cluster): int
    {
        $characters = mb_str_split($cluster, 1, 'UTF-8');
        $width      = array_sum(array_map(self::ofCharacter(...), $characters));

        if (str_contains($cluster, self::EMOJI_FORM) && IntlChar::hasBinaryProperty($characters[0], self::PROPERTY_EMOJI) === true) {
            return 2;
        }
        if (IntlChar::hasBinaryProperty($characters[0], self::PROPERTY_EXTENDED_PICTOGRAPHIC) === true) {
            return min(2, $width);
        }

        return $width;
    }

    /**
     * The number of columns a character takes up on its own.
     *
     * @param  string $character One character
     * @return int
     */
    private static function ofCharacter(string $character): int
    {
        $type = IntlChar::charType($character);
        if (
            $type === IntlChar::CHAR_CATEGORY_NON_SPACING_MARK
            || $type === IntlChar::CHAR_CATEGORY_ENCLOSING_MARK
            || \in_array($character, self::JOINERS, true)
        ) {
            return 0;
        }

        // The vowel and the final consonant of a Hangul syllable are drawn inside its first consonant.
        $syllable = IntlChar::getIntPropertyValue($character, IntlChar::PROPERTY_HANGUL_SYLLABLE_TYPE);
        if ($syllable === IntlChar::HST_VOWEL_JAMO || $syllable === IntlChar::HST_TRAILING_JAMO) {
            return 0;
        }

        $eastAsian = IntlChar::getIntPropertyValue($character, IntlChar::PROPERTY_EAST_ASIAN_WIDTH);

        return $eastAsian === IntlChar::EA_WIDE || $eastAsian === IntlChar::EA_FULLWIDTH ? 2 : 1;
    }
}
