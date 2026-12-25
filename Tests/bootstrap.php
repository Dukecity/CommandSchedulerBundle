<?php

/** @noinspection ALL */

declare(strict_types=1);

use Symfony\Component\ErrorHandler\ErrorHandler;

$file = __DIR__.'/../vendor/autoload.php';
if (!file_exists($file)) {
    throw new RuntimeException('Install dependencies to run test suite.');
}
/** @noinspection PhpIncludeInspection */
require $file;

// https://github.com/symfony/symfony/issues/53812#issuecomment-1962740145
set_exception_handler([new ErrorHandler(), 'handleException']);

// tests in separate processes run this file again: they must not remove the databases and caches of the running suite
$isChildProcess = false !== getenv('COMMAND_SCHEDULER_TEST_RUN');
putenv('COMMAND_SCHEDULER_TEST_RUN=1');

if ($isChildProcess) {
    return;
}

$buildDir = App\Tests\App\TestPaths::buildDir();

if (is_dir($buildDir)) {
    foreach (new FilesystemIterator($buildDir) as $entry) {
        /** @var SplFileInfo $entry */
        // a plain run keeps the directories and reports of Infection (build/infection-<token>, build/infection):
        // a run of `composer mutation` may still use them; an Infection process wipes only its own directory
        if (false === getenv('TEST_TOKEN') && str_starts_with($entry->getFilename(), 'infection')) {
            continue;
        }

        if (!$entry->isDir() || $entry->isLink()) {
            @unlink($entry->getPathname());

            continue;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($entry->getPathname(), RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        /** @var SplFileInfo $fileinfo */
        foreach ($files as $fileinfo) {
            $todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
            @$todo((string) $fileinfo->getRealPath());
        }
        @rmdir($entry->getPathname());
    }
} else {
    // the databases, caches and logs of the tests, and the code coverage if wanted
    mkdir($buildDir, recursive: true);
}
