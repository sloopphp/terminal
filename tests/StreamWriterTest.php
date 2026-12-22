<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests;

use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sloop\Terminal\StreamWriter;
use Sloop\Terminal\Tests\Fixtures\FailingStream;
use Sloop\Terminal\Tests\Fixtures\ShortWriteStream;
use Sloop\Terminal\WriteException;

final class StreamWriterTest extends TestCase
{
    protected function setUp(): void
    {
        stream_wrapper_register('failing', FailingStream::class);
        stream_wrapper_register('short', ShortWriteStream::class);
        ShortWriteStream::$written = '';
        ShortWriteStream::$copy    = null;
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister('failing');
        stream_wrapper_unregister('short');
    }

    public function testWritesTheRestWhenTheStreamTakesOnlyAPart(): void
    {
        StreamWriter::write(self::open('short://3'), 'abcdefgh');

        $this->assertSame('abcdefgh', ShortWriteStream::$written);
    }

    public function testFailsInsteadOfWaitingForAStreamThatCannotBeWaitedFor(): void
    {
        $this->expectException(WriteException::class);
        $this->expectExceptionMessageIs('Could not write to the output: it took nothing and cannot be waited for.');

        StreamWriter::write(self::open('short://0'), 'a');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testWaitsForANonBlockingStreamThatIsFull(): void
    {
        // The reader starts late, so the writer fills the pipe and has to wait for it.
        $process = proc_open(
            [PHP_BINARY, '-r', 'usleep(200000); echo strlen(stream_get_contents(STDIN));'],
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
    #[DataProvider('blockingModes')]
    public function testKeepsWritingWhenSignalsArrive(bool $blocking): void
    {
        $process = proc_open(
            [PHP_BINARY, '-r', 'sleep(3); echo strlen(stream_get_contents(STDIN));'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertNotFalse($process);
        stream_set_blocking($pipes[0], $blocking);
        $signals = new ArrayObject();
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function () use ($signals): void {
            $signals->append(SIGALRM);
            if (\count($signals) < 2) {
                pcntl_alarm(1);
            }
        });
        pcntl_alarm(1);

        StreamWriter::write($pipes[0], str_repeat('x', 1_000_000));
        pcntl_signal(SIGALRM, SIG_DFL);
        fclose($pipes[0]);

        $this->assertSame('1000000', stream_get_contents($pipes[1]));
        $this->assertCount(2, $signals);
        proc_close($process);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function blockingModes(): array
    {
        return ['blocking' => [true], 'non-blocking' => [false]];
    }

    public function testTellsAnInterruptedWaitFromAFailure(): void
    {
        $this->assertTrue(StreamWriter::handleError('stream_select(): Unable to select [4]: Interrupted system call (max_fd=5)'));

        $this->expectExceptionObject(new WriteException('Could not write to the output: stream_select(): Unable to select [9]: Bad file descriptor (max_fd=5)'));
        StreamWriter::handleError('stream_select(): Unable to select [9]: Bad file descriptor (max_fd=5)');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testLeavesAnErrorOfTheCodeOfTheStreamToTheHandlerSetBefore(): void
    {
        // The stream also copies what it takes to a full device.
        ShortWriteStream::$copy = self::open('/dev/full');
        $errors                 = new ArrayObject();
        set_error_handler(static function (int $level, string $message, string $file, int $line) use ($errors): bool {
            $errors->append([$level, $message, basename($file), $line > 0]);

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
            [[E_NOTICE, 'fwrite(): Write of 3 bytes failed with errno=28 No space left on device', 'ShortWriteStream.php', true]],
            $errors->getArrayCopy(),
        );
        // PHP did not deal with it a second time.
        $this->assertNull(error_get_last());
    }

    public function testWritesALongTextInPiecesInTimeThatGrowsWithItsLength(): void
    {
        $bytes = str_repeat('0123456789abcde', 2_000_000);
        $start = hrtime(true);

        StreamWriter::write(self::open('short://4096'), $bytes);

        // 30 MB in about 0.1 s; copying all that is left for each 4 KB takes tens of seconds.
        $this->assertLessThan(5e9, hrtime(true) - $start);
        $this->assertTrue($bytes === ShortWriteStream::$written);
    }

    public function testFailsWhenAStreamThatCannotBeWaitedForFailsWithoutSayingWhy(): void
    {
        $this->expectExceptionObject(new WriteException('Could not write to the output: it took nothing and cannot be waited for.'));

        StreamWriter::write(self::open('short://-1'), 'a');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testFailsWhenTheStreamKeepsFailingWithoutSayingWhy(): void
    {
        FailingStream::$ready = self::open('/dev/null');

        $this->expectExceptionObject(new WriteException('Could not write to the output.'));

        StreamWriter::write(self::open('failing://'), 'a');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testFailsWhenTheDeviceIsFull(): void
    {
        $this->expectException(WriteException::class);
        $this->expectExceptionMessageMatches('/^Could not write to the output: .*No space left on device$/');

        StreamWriter::write(self::open('/dev/full'), 'a');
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
