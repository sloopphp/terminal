<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests;

use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sloop\Terminal\StreamWriter;
use Sloop\Terminal\Tests\Fixtures\ScriptedStream;
use Sloop\Terminal\Tests\Fixtures\ShortWriteStream;
use Sloop\Terminal\Tests\Fixtures\ShutSocket;
use Sloop\Terminal\Tests\Fixtures\TlsConnection;
use Sloop\Terminal\WriteException;
use ValueError;

final class StreamWriterTest extends TestCase
{
    protected function setUp(): void
    {
        // Ends a mutant that writes without end before the time limit of Infection does.
        set_time_limit(5);
        stream_wrapper_register('scripted', ScriptedStream::class);
        stream_wrapper_register('short', ShortWriteStream::class);
        ShortWriteStream::$written = '';
        ScriptedStream::$error     = '';
        ScriptedStream::$exception = null;
        ShortWriteStream::$copy    = null;
    }

    protected function tearDown(): void
    {
        set_time_limit(0);
        stream_wrapper_unregister('scripted');
        stream_wrapper_unregister('short');
    }

    public function testWritesTheRestWhenTheStreamTakesOnlyAPart(): void
    {
        StreamWriter::write(self::open('short://3'), 'abcdefgh');

        $this->assertSame('abcdefgh', ShortWriteStream::$written);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testWaitsForANonBlockingStreamThatIsFull(): void
    {
        // The reader starts late, so the writer fills the pipe and has to wait for it.
        // It stops after one byte too many, or a writer that repeats itself would never end.
        $process = proc_open(
            [PHP_BINARY, '-r', 'usleep(200000); echo strlen(stream_get_contents(STDIN, 1_000_001));'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertNotFalse($process);
        stream_set_blocking($pipes[0], false);

        $before = getrusage();
        StreamWriter::write($pipes[0], str_repeat('x', 1_000_000));
        $after = getrusage();
        fclose($pipes[0]);

        $this->assertSame('1000000', stream_get_contents($pipes[1]));
        proc_close($process);

        // Trying again without waiting would keep the processor busy for the 200 ms.
        self::assertNotFalse($before);
        self::assertNotFalse($after);
        $this->assertLessThan(100_000, self::processorTime($after) - self::processorTime($before));
    }

    #[RequiresPhpExtension('pcntl')]
    #[DataProvider('streamsThatASignalInterrupts')]
    public function testKeepsWritingWhenSignalsArrive(string $kind, bool $blocking): void
    {
        // Without a limit, PHP leaves the waiting to the system call, which the signal ends.
        $timeout = ini_set('default_socket_timeout', '-1');
        $reader  = proc_open(
            [PHP_BINARY, '-r', 'sleep(1); echo strlen(stream_get_contents(STDIN, 1_000_001));'],
            [0 => [$kind, 'r'], 1 => ['pipe', 'w']],
            $pipes,
        );
        ini_set('default_socket_timeout', (string) $timeout);
        self::assertNotFalse($reader);
        stream_set_blocking($pipes[0], $blocking);
        $signals = new ArrayObject();
        pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, static function () use ($signals): void {
            $signals->append(SIGUSR1);
        }, false);
        // Three: the first can end the write and the second the wait, and the third comes after both.
        $sender = proc_open(['sh', '-c', 'for i in 1 2 3; do sleep 0.2; kill -USR1 ' . getmypid() . '; done'], [], $none);
        self::assertNotFalse($sender);

        try {
            StreamWriter::write($pipes[0], str_repeat('x', 1_000_000));
        } finally {
            proc_close($sender);
            pcntl_signal(SIGUSR1, SIG_DFL);
        }
        fclose($pipes[0]);

        $this->assertSame('1000000', stream_get_contents($pipes[1]));
        $this->assertCount(3, $signals);
        proc_close($reader);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function streamsThatASignalInterrupts(): array
    {
        return [
            'pipe'                => ['pipe', true],
            'non-blocking pipe'   => ['pipe', false],
            'socket'              => ['socket', true],
            'non-blocking socket' => ['socket', false],
        ];
    }

    #[RequiresPhpExtension('pcntl')]
    public function testLetsAnExceptionOfASignalHandlerThrough(): void
    {
        $reader = proc_open([PHP_BINARY, '-r', 'sleep(2);'], [0 => ['pipe', 'r']], $pipes);
        self::assertNotFalse($reader);
        stream_set_blocking($pipes[0], false);
        $exception = new ValueError('from the handler', 0, new RuntimeException('the cause'));
        pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, static function () use ($exception): void {
            throw $exception;
        }, false);
        $sender = proc_open(['sh', '-c', 'sleep 0.2; kill -USR1 ' . getmypid()], [], $none);
        self::assertNotFalse($sender);

        try {
            StreamWriter::write($pipes[0], str_repeat('x', 1_000_000));
            self::fail('Nothing was thrown.');
        } catch (ValueError $error) {
            $this->assertSame($exception, $error);
        } finally {
            proc_close($sender);
            pcntl_signal(SIGUSR1, SIG_DFL);
            proc_terminate($reader);
            proc_close($reader);
        }
    }

    public function testTellsAFullStreamFromOneThatRefuses(): void
    {
        $this->assertFalse(StreamWriter::isRefusal(0, false));
        $this->assertTrue(StreamWriter::isRefusal(false, false));
        $this->assertTrue(StreamWriter::isRefusal(0, true));
    }

    public function testGivesAReasonOnlyWhenTheLimitHasPassed(): void
    {
        $this->assertSame('the time limit of the stream has passed.', StreamWriter::reasonOfLimit(['timed_out' => true]));
        $this->assertNull(StreamWriter::reasonOfLimit(['timed_out' => false]));
        $this->assertNull(StreamWriter::reasonOfLimit([]));
    }

    public function testLetsAnExceptionOfTheCodeOfTheStreamThrough(): void
    {
        $exception                 = new ValueError('from the stream');
        ScriptedStream::$results   = [0, 3];
        ScriptedStream::$exception = $exception;

        $this->expectExceptionObject($exception);

        StreamWriter::write(self::open('scripted://'), 'abc');
    }

    public function testTellsAnInterruptedWaitFromAFailure(): void
    {
        $this->assertTrue(StreamWriter::isReady(1, null));
        $this->assertFalse(StreamWriter::isReady(false, 'stream_select(): Unable to select [4]: Interrupted system call (max_fd=5)'));

        $this->expectExceptionObject(new WriteException('Could not write to the output: stream_select(): Unable to select [9]: Bad file descriptor (max_fd=5)'));
        StreamWriter::isReady(false, 'stream_select(): Unable to select [9]: Bad file descriptor (max_fd=5)');
    }

    public function testFailsWhenTheWaitFailsWithoutSayingWhy(): void
    {
        $this->expectExceptionObject(new WriteException('Could not write to the output.'));

        StreamWriter::isReady(false, null);
    }

    public function testKeepsTheReasonOfAStreamThatRefusesToWrite(): void
    {
        set_error_handler(static function (int $level, string $message): never {
            throw new RuntimeException('The application saw: ' . $message);
        });

        try {
            StreamWriter::write(ShutSocket::open(), 'abc');
            self::fail('The write did not fail.');
        } catch (WriteException $exception) {
            $this->assertStringStartsWith('Could not write to the output: fwrite(): Send of 3 bytes failed', $exception->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function blockingModes(): array
    {
        return ['blocking' => [true], 'non-blocking' => [false]];
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testWritesAfterAReadHasPassedTheTimeLimit(): void
    {
        $process = proc_open(
            [PHP_BINARY, '-r', 'usleep(300000); echo strlen(stream_get_contents(STDIN, 1_000_001));'],
            [0 => ['socket', 'r'], 1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertNotFalse($process);
        stream_set_timeout($pipes[0], 0, 10_000);
        fread($pipes[0], 1);
        self::assertTrue(stream_get_meta_data($pipes[0])['timed_out']);
        stream_set_blocking($pipes[0], false);

        StreamWriter::write($pipes[0], str_repeat('x', 1_000_000));
        fclose($pipes[0]);

        $this->assertSame('1000000', stream_get_contents($pipes[1]));
        proc_close($process);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testKeepsTheReasonOfAFailureAfterAReadHasPassedTheTimeLimit(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        self::assertNotFalse($pair);
        stream_set_timeout($pair[0], 0, 10_000);
        fread($pair[0], 1);
        self::assertTrue(stream_get_meta_data($pair[0])['timed_out']);
        stream_socket_shutdown($pair[0], STREAM_SHUT_WR);

        $this->expectException(WriteException::class);
        $this->expectExceptionMessageMatches('/^Could not write to the output: fwrite\(\): Send of 3 bytes failed/');

        StreamWriter::write($pair[0], 'abc');
    }

    public function testKeepsTheReasonWhenTheStreamCannotBeWaitedFor(): void
    {
        $socket = ShutSocket::open();
        stream_filter_append($socket, 'string.toupper', STREAM_FILTER_WRITE);

        $this->expectException(WriteException::class);
        $this->expectExceptionMessageMatches('/^Could not write to the output: fwrite\(\): Send of 3 bytes failed/');

        StreamWriter::write($socket, 'abc');
    }

    public function testReportsAnErrorOfTheCodeOfTheStreamWhileWaitingAsUsual(): void
    {
        ScriptedStream::$results = [0, 3];
        ScriptedStream::$error   = 'from the stream';
        $display                 = ini_set('display_errors', '0');
        $log = ini_set('log_errors', '0');
        error_clear_last();

        StreamWriter::write(self::open('scripted://'), 'abc');
        ini_set('display_errors', (string) $display);
        ini_set('log_errors', (string) $log);

        $this->assertSame('from the stream', error_get_last()['message'] ?? null);
        error_clear_last();
    }

    public function testLeavesAnErrorOfTheCodeOfTheStreamToTheHandlerSetBefore(): void
    {
        // The stream also copies what it takes to a socket that refuses it.
        ShortWriteStream::$copy = ShutSocket::open();
        $errors                 = new ArrayObject();
        set_error_handler(static function (int $level, string $message, string $file, int $line) use ($errors): bool {
            $errors->append([$level, str_starts_with($message, 'fwrite(): Send of 3 bytes failed'), basename($file), $line > 0]);

            return true;
        });
        error_clear_last();

        try {
            StreamWriter::write(self::open('short://3'), 'abc');
        } finally {
            restore_error_handler();
        }

        $this->assertSame('abc', ShortWriteStream::$written);
        $this->assertSame(
            [[PHP_VERSION_ID >= 80600 ? E_WARNING : E_NOTICE, true, 'ShortWriteStream.php', true]],
            $errors->getArrayCopy(),
        );
        // PHP did not deal with it a second time.
        $this->assertNull(error_get_last());
    }

    public function testCopiesOnlyAPieceOfALongTextAtATime(): void
    {
        // PHP hands a user-defined stream 8192 bytes at a time. The 0 ends the first fwrite() after a part.
        $bytes                   = str_repeat('0123456789abcdef', 131_072);
        ScriptedStream::$results = [8192, 0, ...array_fill(0, 255, 8192)];
        $stream                  = self::open('scripted://');
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        StreamWriter::write($stream, $bytes);

        // Copying all of the 2 MB that is left after each part takes time that grows with the square of the length.
        $this->assertLessThan(1_000_000, memory_get_peak_usage() - $before);
        $this->assertSame([], ScriptedStream::$results);
    }

    public function testFailsWhenAStreamThatCannotBeWaitedForFailsWithoutSayingWhy(): void
    {
        $this->expectExceptionObject(new WriteException('Could not write to the output: it took nothing and cannot be waited for.'));

        StreamWriter::write(self::open('short://-1'), 'a');
    }

    /**
     * @param list<int|false> $results
     */
    #[DataProvider('failuresInARow')]
    public function testFailsWhenTheStreamFailsTwiceInARow(array $results): void
    {
        ScriptedStream::$results = $results;

        $this->expectExceptionObject(new WriteException('Could not write to the output.'));

        StreamWriter::write(self::open('scripted://'), 'abc');
    }

    /**
     * @return array<string, array{list<int|false>}>
     */
    public static function failuresInARow(): array
    {
        return ['at once' => [[false, false, 3]], 'nothing taken' => [[0, 0, 3]], 'nothing taken, then a failure' => [[0, false, 3]], 'after a part' => [[false, 1, false, false, false, 2]]];
    }

    /**
     * @param list<int|false> $results
     */
    #[DataProvider('failuresThatPass')]
    public function testGoesOnAfterASingleFailure(array $results): void
    {
        ScriptedStream::$results = $results;

        StreamWriter::write(self::open('scripted://'), 'abc');

        $this->assertSame([], ScriptedStream::$results);
    }

    /**
     * @return array<string, array{list<int|false>}>
     */
    public static function failuresThatPass(): array
    {
        return ['once' => [[false, 3]], 'full once' => [[0, 3]], 'before and after a part' => [[false, 1, false, false, 2]]];
    }

    public function testPutsTheErrorHandlerBack(): void
    {
        $handler = static fn (): bool => true;
        set_error_handler($handler);
        StreamWriter::write(self::open('short://3'), 'abcdefgh');
        try {
            StreamWriter::write(self::open('short://0'), 'a');
        } catch (WriteException) {
        }
        $current = set_error_handler(null);
        restore_error_handler();
        restore_error_handler();

        $this->assertSame($handler, $current);
    }

    // The tests below never end when the loop of write() is broken. They come last, so that another one fails first.

    public function testFailsInsteadOfWaitingForAStreamThatCannotBeWaitedFor(): void
    {
        $this->expectException(WriteException::class);
        $this->expectExceptionMessageIs('Could not write to the output: it took nothing and cannot be waited for.');

        StreamWriter::write(self::open('short://0'), 'a');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresPhpExtension('openssl')]
    #[DataProvider('blockingModes')]
    public function testFailsWhenTheOtherEndOfATlsConnectionIsGone(bool $blocking): void
    {
        // fwrite() returns 0 here, not false. Data nobody has read turns the close into a reset.
        [$stream, $peer] = TlsConnection::open();
        fwrite($stream, 'a');
        usleep(50_000);
        fclose($peer);
        usleep(50_000);
        stream_set_blocking($stream, $blocking);

        $this->expectException(WriteException::class);
        $this->expectExceptionMessageMatches('/^Could not write to the output: fwrite\(\): SSL operation failed/');

        StreamWriter::write($stream, 'abc');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testKeepsToTheTimeLimitOfTheStream(): void
    {
        // Nobody reads from the other end.
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        self::assertNotFalse($pair);
        stream_set_timeout($pair[0], 0, 100_000);

        $this->expectException(WriteException::class);
        $this->expectExceptionMessageMatches('/^Could not write to the output: fwrite\(\): Send of \d+ bytes failed with errno=11 /');

        StreamWriter::write($pair[0], str_repeat('x', 1_000_000));
    }

    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresPhpExtension('openssl')]
    public function testKeepsToTheTimeLimitOfATlsConnection(): void
    {
        // Nobody reads from the other end, and fwrite() returns false without an error.
        [$stream, $peer] = TlsConnection::open();
        stream_set_blocking($stream, true);
        stream_set_timeout($stream, 0, 100_000);

        try {
            StreamWriter::write($stream, str_repeat('x', 10_000_000));
            self::fail('The write did not fail.');
        } catch (WriteException $exception) {
            $this->assertSame('Could not write to the output: the time limit of the stream has passed.', $exception->getMessage());
        } finally {
            fclose($peer);
        }
    }

    /**
     * @return resource
     */
    private static function open(string $path)
    {
        $stream = fopen($path, 'w');
        self::assertNotFalse($stream);

        return $stream;
    }

    /**
     * @param array<mixed> $usage
     */
    private static function processorTime(array $usage): int
    {
        $total = 0;
        foreach (['ru_utime.tv_sec' => 1_000_000, 'ru_stime.tv_sec' => 1_000_000, 'ru_utime.tv_usec' => 1, 'ru_stime.tv_usec' => 1] as $key => $microseconds) {
            self::assertIsInt($usage[$key]);
            $total += $usage[$key] * $microseconds;
        }

        return $total;
    }
}
