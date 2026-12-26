<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Sloop\Terminal\Output;
use Sloop\Terminal\Style;
use Sloop\Terminal\Tests\Fixtures\ShutSocket;
use Sloop\Terminal\Text;
use Sloop\Terminal\WriteException;
use TypeError;

final class OutputTest extends TestCase
{
    protected function setUp(): void
    {
        // Ends a mutant that writes without end before the time limit of Infection does.
        set_time_limit(5);
    }

    protected function tearDown(): void
    {
        set_time_limit(0);
    }

    public function testLineWritesThePartsAndEndsTheLine(): void
    {
        $this->assertSame("Created: a.php\n", self::written(false, static function (Output $output): void {
            $output->line('Created: ', new Text('a.php', Style::Green));
        }));
    }

    public function testLineWithoutPartsWritesAnEmptyLine(): void
    {
        $this->assertSame("\n", self::written(true, static function (Output $output): void {
            $output->line();
        }));
    }

    public function testLineWritesTheStylesAroundTheirTextOnly(): void
    {
        $this->assertSame("a \e[1;4;32mb\e[0m c\n", self::written(true, static function (Output $output): void {
            $output->line('a ', new Text('b', Style::Bold, Style::Underline, Style::Green), new Text(' c'), new Text('', Style::Red));
        }));
    }

    public function testLineKeepsLineFeedsAndTabsAndShowsOtherControls(): void
    {
        $this->assertSame("a\n\tb" . '\e[2J' . "\e[31mc\n" . '\r' . "\e[0m\n", self::written(true, static function (Output $output): void {
            $output->line("a\n\tb\e[2J", new Text("c\n\r", Style::Red));
        }));
    }

    public function testLinePartsCannotFormACharacterTogether(): void
    {
        $this->assertSame('\xE6\x97\xA5' . "\n", self::written(false, static function (Output $output): void {
            $output->line("\xE6", "\x97\xA5");
        }));
    }

    public function testTableAlignsTheColumns(): void
    {
        $expected = "Migration   Status   At\n"
            . "日本_users  applied  10:00\n"
            . "x\\ny        pending\n"
            . "                     11:00\n"
            . "\n";

        $this->assertSame($expected, self::written(false, static function (Output $output): void {
            $output->table(['Migration', 'Status', 'At'], [
                ['日本_users', new Text('applied', Style::Green), '10:00'],
                ["x\ny", 'pending', ''],
                ['', '', '11:00'],
                ['', '', ''],
            ]);
        }));
    }

    public function testTableKeepsTheSpacesOfTheLastCell(): void
    {
        $this->assertSame("a  b\n1  2 \n", self::written(false, static function (Output $output): void {
            $output->table(['a', 'b'], [['1', '2 ']]);
        }));
    }

    public function testTableWritesBoldHeadersAndPadsOutsideTheStyles(): void
    {
        $this->assertSame("\e[1mName\e[0m  \e[1mState" . '\t' . "\e[0m\n\e[32mok\e[0m    \e[31m" . '\e' . "\e[0m\n", self::written(true, static function (Output $output): void {
            $output->table(['Name', "State\t"], [[new Text('ok', Style::Green), new Text("\e", Style::Red)]]);
        }));
    }

    public function testTableGivesAnEmptyColumnNoWidth(): void
    {
        $this->assertSame("a    b\n1    2\n", self::written(false, static function (Output $output): void {
            $output->table(['a', '', 'b'], [['1', '', '2']]);
        }));
    }

    public function testTableWithoutRowsWritesTheHeaders(): void
    {
        $this->assertSame("a  b\n", self::written(false, static function (Output $output): void {
            $output->table(['a', 'b'], []);
        }));
    }

    /**
     * @param array<array-key, string>                   $headers
     * @param array<array-key, array<array-key, string>> $rows
     */
    #[DataProvider('misalignedTables')]
    public function testTableRefusesRowsThatDoNotLineUpBeforeWritingAnything(array $headers, array $rows, string $message): void
    {
        $stream = self::memory();
        try {
            // @phpstan-ignore argument.type, argument.type (the wrong shapes are what is tested)
            new Output($stream)->table($headers, $rows);
            $this->fail('No exception was thrown.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($message, $exception->getMessage());
            $this->assertSame(0, ftell($stream));
        }
    }

    /**
     * @return array<string, array{array<array-key, string>, array<array-key, array<array-key, string>>, string}>
     */
    public static function misalignedTables(): array
    {
        return [
            'no header'         => [[], [], 'The headers of a table must be a list with at least one header.'],
            'headers with keys' => [['a' => 'b'], [], 'The headers of a table must be a list with at least one header.'],
            'rows with keys'    => [['a'], ["\e[2J" => ['1', '2']], 'The rows of a table must be a list, got an array with keys.'],
            'too few cells'     => [['a', 'b'], [['1', '2'], ['1']], 'Row 1 of the table must have as many cells as there are headers (2), got 1.'],
            'too many cells'    => [['a'], [['1', '2']], 'Row 0 of the table must have as many cells as there are headers (1), got 2.'],
            'row with keys'     => [['a', 'b'], [['b' => '2', 'a' => '1']], 'Row 0 of the table must be a list, got an array with keys.'],
        ];
    }

    /**
     * @param list<mixed>       $headers
     * @param list<list<mixed>> $rows
     */
    #[DataProvider('tablesOfOtherTypes')]
    public function testTableRefusesCellsOfOtherTypes(array $headers, array $rows): void
    {
        $this->expectException(TypeError::class);

        // @phpstan-ignore argument.type, argument.type (the wrong types are what is tested)
        new Output(self::memory())->table($headers, $rows);
    }

    /**
     * @return array<string, array{list<mixed>, list<list<mixed>>}>
     */
    public static function tablesOfOtherTypes(): array
    {
        return [
            'header' => [[1.5], []],
            'cell'   => [['a'], [[false]]],
        ];
    }

    public function testLeavesStylesOutWhereTheStreamIsNotATerminal(): void
    {
        $this->assertSame("a\n", self::written(null, static function (Output $output): void {
            $output->line(new Text('a', Style::Red));
        }));
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testWritesStylesToATerminalUnlessTheEnvironmentTurnsThemOff(): void
    {
        $this->assertSame("\e[31ma\e[0m\r\n", self::writtenToATerminal(['TERM' => 'xterm']));
        $this->assertSame("a\r\n", self::writtenToATerminal(['TERM' => 'xterm', 'NO_COLOR' => '1']));
        $this->assertSame("a\r\n", self::writtenToATerminal(['TERM' => 'dumb']));
    }

    public function testRefusesWhatIsNotAnOpenStream(): void
    {
        $closed = self::memory();
        fclose($closed);

        foreach (['string' => 'php://stdout', 'resource (closed)' => $closed, 'resource (stream-context)' => stream_context_create()] as $type => $stream) {
            try {
                // @phpstan-ignore argument.type (the wrong types are what is tested)
                new Output($stream);
                $this->fail('No error was thrown for ' . $type . '.');
            } catch (TypeError $error) {
                $this->assertSame(
                    'Sloop\Terminal\Output::__construct(): Argument #1 ($stream) must be an open stream, ' . $type . ' given',
                    $error->getMessage(),
                );
            }
        }
    }

    public function testTakesAPersistentStream(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $client = stream_socket_client('tcp://' . stream_socket_get_name($server, false), flags: STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT);
        self::assertNotFalse($client);
        $this->assertSame('persistent stream', get_resource_type($client));
        // set_time_limit() does not count the time the writer waits.
        stream_set_timeout($client, 2);

        new Output($client)->line('a');
        $connection = stream_socket_accept($server);
        self::assertNotFalse($connection);
        $this->assertSame("a\n", fgets($connection));
        fclose($client);
    }

    public function testTableDoesNotHoldThePaddingOfAllRows(): void
    {
        $stream = fopen(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w');
        self::assertNotFalse($stream);
        $rows = array_fill(0, 2_000, ['a', 'b']);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        new Output($stream)->table(['a', 'b'], [[str_repeat('x', 10_000), 'b'], ...$rows]);

        // The table is 20 MB.
        $this->assertLessThan(5_000_000, memory_get_peak_usage() - $before);
    }

    public function testFailsWhenTheStreamHasBeenClosed(): void
    {
        $stream = self::memory();
        $output = new Output($stream);
        fclose($stream);

        $this->expectException(TypeError::class);

        $output->line('a');
    }

    public function testFailsWhenTheStreamDoesNotTakeTheLine(): void
    {
        $this->expectException(WriteException::class);
        $this->expectExceptionMessageMatches('/^Could not write to the output: fwrite\(\): .+/');

        new Output(ShutSocket::open())->line('a');
    }

    /**
     * @param callable(Output): void $write
     */
    private static function written(?bool $colors, callable $write): string
    {
        $stream = self::memory();
        $write(new Output($stream, $colors));
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /**
     * @return resource
     */
    private static function memory()
    {
        $stream = fopen('php://memory', 'w+');
        self::assertNotFalse($stream);

        return $stream;
    }

    /**
     * @param array<string, string> $environment
     */
    private static function writtenToATerminal(array $environment): string
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/Fixtures/red_line.php'], [1 => ['pty']], $pipes, null, $environment);
        self::assertNotFalse($process);

        // Reading a pseudo terminal fails with EIO once the process has ended, after everything it wrote is read.
        $output = '';
        set_error_handler(static fn (): bool => true);
        while (($read = fread($pipes[1], 1024)) !== false && $read !== '') {
            $output .= $read;
        }
        restore_error_handler();
        proc_close($process);

        return $output;
    }
}
