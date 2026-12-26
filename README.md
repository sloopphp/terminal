# Sloop Terminal

Styled text and tables for the terminal, with control characters made visible.

> **Status**: Early development

## Requirements

- PHP 8.5+ with `ext-intl` (ICU 62 or later) and `ext-mbstring`

## Installation

The package is not on Packagist. Add the repository to your `composer.json`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/sloopphp/terminal" }
    ],
    "require": {
        "sloopphp/terminal": "dev-main"
    }
}
```

## Usage

```php
use Sloop\Terminal\Output;
use Sloop\Terminal\Style;
use Sloop\Terminal\Text;

$out = new Output(STDOUT);

$out->line('Created: ', new Text('app/Controllers/UserController.php', Style::Green));

$out->table(['Migration', 'Status', 'Applied at'], [
    ['20261222_create_users', new Text('applied', Style::Green), '2026-12-22 10:00'],
    ['20261223_add_index', new Text('pending', Style::Yellow), ''],
]);
```

```
Created: app/Controllers/UserController.php
Migration              Status   Applied at
20261222_create_users  applied  2026-12-22 10:00
20261223_add_index     pending
```

Create a second `Output` with `STDERR` for errors.

### Styles

`Bold`, `Underline` and eight colors: `Black`, `Red`, `Green`, `Yellow`, `Blue`, `Magenta`, `Cyan` and `White`.
A `Text` takes any number of styles but only one color; a second one throws an `InvalidArgumentException`.

Styles are written only when the stream is a terminal that shows them. They are left out when

- the [`NO_COLOR`](https://no-color.org) environment variable is set to anything but an empty string,
- the stream is a file or a pipe,
- `TERM` is `dumb`, or
- the Windows console does not read escape sequences.

Pass `true` or `false` as the second argument of `Output` to decide yourself.

### Control characters

Text is shown, not acted on. Escape sequences, other control characters, format characters, characters that Unicode has
not assigned and bytes that are not UTF-8 come out in a visible notation, so data from outside cannot clear the screen or
rewrite a line:

```php
$out->line("a\e[2Jb"); // a\e[2Jb
```

- Two letters that show nothing, U+3164 and U+FFA0, and the line and paragraph separators come out in the notation too.
- Characters that writing needs are left as they are although they do not show: the joiners, those that choose the shape of
  the one before them, such as variation selectors, the Hangul fillers U+115F and U+1160, the combining grapheme joiner
  U+034F and the Khmer vowels U+17B4 and U+17B5.
- Line feeds and tabs work as usual in `line()` and come out as `\n` and `\t` in a table cell.
- A carriage return comes out as `\r`, also before a line feed.
- Text that already contains the two characters `\e` looks the same as an escaped one.
- Flags made of tag characters, such as the one of England, come out as a black flag and the notation of the tags.

### Tables

Columns are left-aligned and as wide as their widest cell. A row wider than the terminal is not cut. Every row must have
one cell per header, otherwise `table()` throws an `InvalidArgumentException` before it writes anything. Cells are strings
or `Text`: turn numbers, booleans and `null` into strings first.

### Errors

A stream that does not take the output, such as a closed pipe (`command | head`) or a full disk, throws a
`Sloop\Terminal\WriteException`.

Where PHP does not report that text was lost, there is no exception. This happens with

- a stream filter (`stream_filter_append()`), when the stream takes only a part: it is non-blocking and full, a signal
  arrives, or its time limit passes,
- `php://output`, when its reader has gone (by default PHP ends the script then), and
- `compress.zlib://`, when the disk is full.

On PHP 8.6, the context of a stream can set `error_mode`:

- With `StreamErrorMode::Exception`, a socket throws PHP's own `StreamException` instead of a `WriteException`.
- With `StreamErrorMode::Silent`, PHP does not report that a TLS connection is gone. Writing to it does not end, or, when
  the stream has a filter, the text is lost without an exception.
- With either, when a file or a pipe has a filter and takes only a part of the text, because the disk is full or the reader
  has gone, the rest can be lost without an exception.

A stream that is full is waited for. A limit set with `stream_set_timeout()` ends the wait of a blocking stream only. On
a socket without TLS, PHP starts the limit again at every signal, so signals that keep coming hold it off.

While `Output` writes or waits, an error raised by other PHP code that runs then, such as a user-defined filter, a signal
handler or `stream_cast()` of a user-defined stream, goes to PHP's own error handling, not to the handler set with
`set_error_handler()`. The errors of `stream_write()` do reach that handler. A warning of a filter that PHP provides, such
as `convert.iconv.*`, throws a `WriteException`.

## Development

```bash
composer install
git config core.hooksPath .githooks       # check commit messages, scan for secrets
.claude/quality-gate.sh                   # static checks and tests
.claude/quality-gate.sh --with-mutation   # also run mutation testing
```

The hooks run from the branch you have checked out, so read the changes to `.githooks/` before you check out a branch from
a fork.

## License

MIT License. See [LICENSE](LICENSE) for details.
