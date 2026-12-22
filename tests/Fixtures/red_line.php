<?php

declare(strict_types=1);

// Writes one red line to STDOUT, for the tests that need a process of their own.

use Sloop\Terminal\Output;
use Sloop\Terminal\Style;
use Sloop\Terminal\Text;

require __DIR__ . '/../../vendor/autoload.php';

new Output(STDOUT)->line(new Text('a', Style::Red));
