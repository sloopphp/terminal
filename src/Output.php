<?php

declare(strict_types=1);

namespace Sloop\Terminal;

use InvalidArgumentException;
use RuntimeException;
use TypeError;

/**
 * Writes lines and tables to a terminal, a file or a pipe.
 *
 * Text is shown as it is written: characters that would make a terminal act,
 * such as the escape sequences that clear the screen, come out in a visible
 * notation (`\e[2J`). Styles are given with Text and are left out where the
 * output does not show them.
 */
final readonly class Output
{
    /**
     * Number of spaces between two columns of a table.
     *
     * @var int
     */
    private const int COLUMN_GAP = 2;

    /**
     * Stream to write to.
     *
     * @var resource
     */
    private mixed $stream;

    /**
     * Whether to write the styles.
     *
     * @var bool
     */
    private bool $colors;

    /**
     * Create an output that writes to a stream.
     *
     * Without $colors, styles are written when the stream is a terminal that
     * shows them, unless the NO_COLOR environment variable is set to anything
     * but an empty string or TERM is "dumb".
     *
     * @param  resource  $stream Stream to write to, such as STDOUT or STDERR
     * @param  bool|null $colors Whether to write the styles, or null to decide from the stream and the environment
     * @throws TypeError If $stream is not an open stream
     */
    public function __construct(mixed $stream, ?bool $colors = null)
    {
        if (!\is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new TypeError(self::class . '::__construct(): Argument #1 ($stream) must be an open stream, ' . get_debug_type($stream) . ' given');
        }

        $this->stream = $stream;
        $this->colors = $colors ?? ColorSupport::of($stream);
    }

    /**
     * Write the parts one after another and end the line.
     *
     * Line feeds and tabs in a part work as such. Other control characters come
     * out in the visible notation, a carriage return as `\r`.
     *
     * @param  string|Text      ...$parts Parts of the line; none writes an empty line
     * @return void
     * @throws RuntimeException If PCRE fails on a part
     * @throws WriteException   If the stream does not take the line
     */
    public function line(string|Text ...$parts): void
    {
        $line = '';
        foreach ($parts as $part) {
            $line .= $part instanceof Text
                ? $this->styled(VisibleText::multiLine($part->text), $part->styles)
                : VisibleText::multiLine($part);
        }

        StreamWriter::write($this->stream, $line . "\n");
    }

    /**
     * Write a table with left-aligned columns and bold headers.
     *
     * Every row takes one line, so line feeds and tabs in a cell come out in
     * the visible notation. A row wider than the terminal is not cut.
     *
     * @param  list<string>             $headers Header of each column
     * @param  list<list<string|Text>>  $rows    Rows, each with one cell per header
     * @return void
     * @throws InvalidArgumentException If there is no header, or a row is not a list with one cell per header
     * @throws RuntimeException         If PCRE fails on a cell
     * @throws WriteException           If the stream does not take the table
     */
    public function table(array $headers, array $rows): void
    {
        self::requireSameColumns($headers, $rows);

        $lines = [array_map(static fn (string $header): Text => new Text(VisibleText::singleLine($header), Style::Bold), $headers)];
        foreach ($rows as $row) {
            $lines[] = array_map(self::singleLineCell(...), $row);
        }

        $columns = array_fill(0, \count($headers), 0);
        $widths  = [];
        foreach ($lines as $number => $cells) {
            foreach ($cells as $column => $cell) {
                $width                    = DisplayWidth::of($cell->text);
                $widths[$number][$column] = $width;
                $columns[$column]         = max($columns[$column], $width);
            }
        }

        $table = '';
        foreach ($lines as $number => $cells) {
            $padding = '';
            foreach ($cells as $column => $cell) {
                // Kept back until a cell follows, so that a row ending in empty cells has no trailing spaces.
                if ($cell->text !== '') {
                    $table  .= $padding . $this->styled($cell->text, $cell->styles);
                    $padding = '';
                }
                $padding .= str_repeat(' ', $columns[$column] - $widths[$number][$column] + self::COLUMN_GAP);
            }
            $table .= "\n";
        }

        StreamWriter::write($this->stream, $table);
    }

    /**
     * Refuse headers and rows that do not line up.
     *
     * @param  array<array-key, string>                        $headers Header of each column
     * @param  array<array-key, array<array-key, string|Text>> $rows    Rows of the table
     * @return void
     * @throws InvalidArgumentException                        If there is no header, or a row is not a list with one cell per header
     */
    private static function requireSameColumns(array $headers, array $rows): void
    {
        if ($headers === [] || !array_is_list($headers)) {
            throw new InvalidArgumentException('The headers of a table must be a list with at least one header.');
        }

        foreach ($rows as $number => $row) {
            if (!array_is_list($row)) {
                throw new InvalidArgumentException('Row ' . $number . ' of the table must be a list, got an array with keys.');
            }
            if (\count($row) !== \count($headers)) {
                throw new InvalidArgumentException('Row ' . $number . ' of the table must have ' . \count($headers) . ' cells, got ' . \count($row) . '.');
            }
        }
    }

    /**
     * The cell with its text on one line.
     *
     * @param  string|Text      $cell Cell of a table
     * @return Text
     * @throws RuntimeException If PCRE fails on the text
     */
    private static function singleLineCell(string|Text $cell): Text
    {
        return $cell instanceof Text
            ? new Text(VisibleText::singleLine($cell->text), ...$cell->styles)
            : new Text(VisibleText::singleLine($cell));
    }

    /**
     * The text with the escape sequences of its styles around it, when styles are written.
     *
     * @param  string      $text   Text in the visible notation
     * @param  list<Style> $styles Styles to show it in
     * @return string
     */
    private function styled(string $text, array $styles): string
    {
        if (!$this->colors || $styles === [] || $text === '') {
            return $text;
        }

        return "\e[" . implode(';', array_column($styles, 'value')) . 'm' . $text . "\e[0m";
    }
}
