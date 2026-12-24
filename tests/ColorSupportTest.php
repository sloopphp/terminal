<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Sloop\Terminal\ColorSupport;

final class ColorSupportTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->environment = ['NO_COLOR' => getenv('NO_COLOR'), 'TERM' => getenv('TERM')];
        putenv('NO_COLOR');
        putenv('TERM=xterm');
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testReadsTheStreamAndTheEnvironment(): void
    {
        // The master side of a pseudo terminal.
        $terminal = fopen('/dev/ptmx', 'r+');
        self::assertNotFalse($terminal);
        $this->assertTrue(ColorSupport::of($terminal));

        putenv('TERM=dumb');
        $this->assertFalse(ColorSupport::of($terminal));

        putenv('TERM=xterm');
        putenv('NO_COLOR=1');
        $this->assertFalse(ColorSupport::of($terminal));
    }

    #[DataProvider('environments')]
    public function testDecidesFromTheEnvironment(
        string|false $noColor,
        bool $isTerminal,
        string|false $term,
        bool $readsSequences,
        bool $expected,
    ): void {
        $this->assertSame($expected, ColorSupport::decide($noColor, $isTerminal, $term, $readsSequences));
    }

    /**
     * @return array<string, array{string|false, bool, string|false, bool, bool}>
     */
    public static function environments(): array
    {
        return [
            'terminal'                       => [false, true, 'xterm-256color', true, true],
            'terminal without TERM'          => [false, true, false, true, true],
            'NO_COLOR is empty'              => ['', true, 'xterm', true, true],
            'NO_COLOR is set'                => ['1', true, 'xterm', true, false],
            'NO_COLOR is zero'               => ['0', true, 'xterm', true, false],
            'not a terminal'                 => [false, false, 'xterm', true, false],
            'dumb terminal'                  => [false, true, 'dumb', true, false],
            'terminal that prints sequences' => [false, true, 'xterm', false, false],
        ];
    }
}
