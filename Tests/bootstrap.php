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

if (is_dir(__DIR__.'/../build')) {
    // echo "Removing files in the build directory.\n".__DIR__."\n";
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(__DIR__.'/../build/', RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    /** @var SplFileInfo $fileinfo */
    foreach ($files as $fileinfo) {
        $todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
        @$todo((string) $fileinfo->getRealPath());
    }
} else {
    // Creating the build dir, to output some potential datas, and the code coverage if wanted
    mkdir(__DIR__.'/../build');
}
