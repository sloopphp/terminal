<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php84\Rector\Foreach_\ForeachToArrayAllRector;
use Rector\Php84\Rector\Foreach_\ForeachToArrayAnyRector;

// Rector runs PHPStan inside and, by default, keeps its caches in
// sys_get_temp_dir(), shared by every worktree. As with phpstan.neon's tmpDir,
// that cache holds the stub paths of the worktree that wrote it first, and the
// others fail once that worktree is removed. Both caches go under build/
// (git-ignored) instead. They are kept apart because the PHPStan inside Rector
// writes its own cache/ under the container directory.
// Rector refuses a container cache directory that does not exist yet (a fresh
// checkout has no build/), so it is created here, the one place that the gate,
// CI and a direct run all go through.
$containerCacheDirectory = __DIR__ . '/build/rector/container';
if (!\is_dir($containerCacheDirectory)) {
    \mkdir($containerCacheDirectory, 0o777, true);
}

return RectorConfig::configure()
    ->withCache(cacheDirectory: __DIR__ . '/build/rector/files', containerCacheDirectory: $containerCacheDirectory)
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    // The target version is detected automatically from require."php" (^8.5)
    // in composer.json. codingStyle / naming from withPreparedSets() are left
    // disabled: they mix in a large number of rewrites unrelated to the PHP
    // version, making the diff unreviewable.
    ->withPhpSets()
    ->withConfiguredRule(ClassPropertyAssignToConstructorPromotionRector::class, [
        // The default (true) renames constructor parameters to match property
        // names, which breaks callers that use named arguments.
        ClassPropertyAssignToConstructorPromotionRector::RENAME_PROPERTY => false,
    ])
    ->withSkip([
        // foreach is faster than array_any() / array_all().
        ForeachToArrayAnyRector::class,
        ForeachToArrayAllRector::class,
    ]);
