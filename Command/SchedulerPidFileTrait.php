<?php

namespace Dukecity\CommandSchedulerBundle\Command;

/**
 * Shared handling of the scheduler daemon PID file (scheduler:start / scheduler:stop).
 *
 * The PID file decides which process gets a signal: never trust a file that another user could have
 * planted or redirected (symlink).
 *
 * @internal
 */
trait SchedulerPidFileTrait
{
    /**
     * @throws \RuntimeException if the file is a symlink, not a regular file or owned by another user
     */
    private function assertSafePidFile(string $pidFile): void
    {
        if (is_link($pidFile) || !is_file($pidFile)) {
            throw new \RuntimeException(sprintf('The PID file "%s" is not a regular file, refusing to use it.', $pidFile));
        }

        if (function_exists('posix_geteuid') && fileowner($pidFile) !== posix_geteuid()) {
            throw new \RuntimeException(sprintf('The PID file "%s" is owned by another user, refusing to use it.', $pidFile));
        }
    }

    /**
     * @return int the PID, 0 if the file content is not a valid PID
     *
     * @throws \RuntimeException if the PID file is not safe to use
     */
    private function readPidFile(string $pidFile): int
    {
        $this->assertSafePidFile($pidFile);

        $content = trim((string) file_get_contents($pidFile));

        return ctype_digit($content) ? (int) $content : 0;
    }
}
