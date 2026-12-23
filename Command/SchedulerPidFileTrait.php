<?php

namespace Dukecity\CommandSchedulerBundle\Command;

/**
 * Shared handling of the scheduler daemon PID file (scheduler:start / scheduler:stop).
 *
 * The PID file decides which process gets a signal: never trust a file that another user could have
 * planted or redirected (symlink).
 *
 * The running scheduler holds an exclusive lock (flock) on its PID file. A file nobody holds a lock on is stale
 * (crash, kill -9, reboot, container restart): its PID may belong to an unrelated process by now, which must
 * neither block scheduler:start nor receive the signal of scheduler:stop.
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
     * Is the PID file locked by a running scheduler? Call assertSafePidFile() first.
     */
    private function isPidFileLocked(string $pidFile): bool
    {
        // "e": the descriptor is not inherited by processes started meanwhile
        $handle = @fopen($pidFile, 'r+e');
        if (false === $handle) {
            // can't be checked: assume it is running, never remove the file of a running scheduler
            return true;
        }

        try {
            $locked = !flock($handle, LOCK_EX | LOCK_NB);

            if (!$locked) {
                flock($handle, LOCK_UN);
            }

            return $locked;
        } finally {
            fclose($handle);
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
