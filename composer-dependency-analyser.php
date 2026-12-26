<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$config = new Configuration();

// The tests that send a signal are skipped without ext-pcntl. It is not in
// require-dev because composer install would then fail on Windows, which does not
// have it. The analyser knows the functions of loaded extensions only, and it
// reports an ignored error that does not occur.
if (extension_loaded('pcntl')) {
    $config->ignoreErrorsOnExtensionAndPath('ext-pcntl', __DIR__ . '/tests/StreamWriterTest.php', [ErrorType::SHADOW_DEPENDENCY]);
}

return $config;
