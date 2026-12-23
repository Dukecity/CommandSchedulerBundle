#!/usr/bin/env php
<?php

/*
 * Fails if a statement is not covered by the tests, and lists the uncovered lines (as annotations in GitHub Actions).
 *
 *     vendor/bin/phpunit --coverage-clover build/logs/clover.xml
 *     php bin/check-coverage.php build/logs/clover.xml
 */

declare(strict_types=1);

$report = $argv[1] ?? 'build/logs/clover.xml';
$xml = is_file($report) ? simplexml_load_file($report) : false;

if (false === $xml) {
    fwrite(STDERR, sprintf("The coverage report \"%s\" is missing or no valid XML.\n", $report));
    exit(2);
}

$root = dirname(__DIR__).'/';
$statements = 0;
$uncovered = 0;

foreach ($xml->xpath('//file') ?: [] as $file) {
    $path = str_replace($root, '', (string) $file['name']);

    foreach ($file->line as $line) {
        if ('stmt' !== (string) $line['type']) {
            continue;
        }

        ++$statements;

        if (0 === (int) $line['count']) {
            ++$uncovered;
            echo false !== getenv('GITHUB_ACTIONS')
                ? sprintf("::error file=%s,line=%d::Not covered by a test\n", $path, $line['num'])
                : sprintf("%s:%d\n", $path, $line['num']);
        }
    }
}

// an empty report must not pass as "nothing uncovered"
if (0 === $statements) {
    fwrite(STDERR, sprintf("The coverage report \"%s\" contains no statements.\n", $report));
    exit(2);
}

printf("%d of %d statements covered\n", $statements - $uncovered, $statements);

exit(0 === $uncovered ? 0 : 1);
