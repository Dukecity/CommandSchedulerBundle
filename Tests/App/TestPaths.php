<?php

declare(strict_types=1);

namespace App\Tests\App;

/**
 * The directory of the test databases, caches, logs and pid file: build/, wiped by Tests/bootstrap.php.
 *
 * Infection runs several test processes at once and gives each one a TEST_TOKEN: each gets its own directory
 * (build/infection-<token>), so they don't share SQLite files and caches or wipe each other's.
 */
final class TestPaths
{
    public static function buildDir(): string
    {
        $buildDir = \dirname(__DIR__, 2).'/build';
        $token = getenv('TEST_TOKEN');

        return false === $token || '' === $token ? $buildDir : $buildDir.'/infection-'.$token;
    }
}
