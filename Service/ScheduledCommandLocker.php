<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Schedule\LockTimeout;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Every change of the "locked" state of a scheduled command: locked when an execution starts, unlocked when it
 * ends, and unlocked manually (scheduler:unlock, GUI) after a crash.
 *
 * The lock is a row in the database (not a process lock), so it also prevents parallel executions by schedulers on
 * other hosts.
 */
class ScheduledCommandLocker
{
    private LoggerInterface $logger;

    public function __construct(
        private readonly ScheduledCommandStore $store,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Lock the command for an execution: reload it with SELECT ... FOR UPDATE, it could have been locked by another
     * process in the meantime, then mark it as locked and started now.
     *
     * @return ScheduledCommandInterface|null the locked, managed command; null if it is locked by another process
     *                                        (or could not be locked)
     */
    public function acquire(ScheduledCommandInterface $command): ?ScheduledCommandInterface
    {
        $connection = $this->store->getEntityManager()->getConnection();
        $connection->beginTransaction();

        try {
            // http://dev.mysql.com/doc/refman/5.7/en/innodb-locking-reads.html
            $notLockedCommand = $this->store->getNotLockedCommand($command);

            if (null === $notLockedCommand) {
                $connection->rollBack();

                return null;
            }

            $notLockedCommand->setLastExecution($this->store->now());
            $notLockedCommand->setLocked(true);
            $this->store->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->logger->error('ScheduledCommand could not be locked', [
                'name' => $command->getName(),
                'message' => $e->getMessage(),
            ]);

            return null;
        }

        return $notLockedCommand;
    }

    /**
     * End an execution: store the return code, unlock the command and reset "execute immediately".
     * The command is reloaded: the executed command may have cleared or reset the entity manager.
     */
    public function release(int $id, int $returnCode): void
    {
        $command = $this->store->find($id);

        if (null === $command) {
            // removed while it was running (e.g. by the executed command itself)
            $this->logger->notice('ScheduledCommand removed during its execution', ['id' => $id]);

            return;
        }

        $command->setLastReturnCode($returnCode);
        $command->setLocked(false);
        $command->setExecuteImmediately(false);
        $this->store->flush();
    }

    /**
     * Unlock a command manually (e.g. after a crash). The change is not flushed: call ScheduledCommandStore::flush().
     *
     * @param int|null $timeout null: unlock unconditionally; seconds: only if the lock is older (see LockTimeout),
     *                          so a command that may still be running is not unlocked (parallel execution)
     */
    public function unlock(ScheduledCommandInterface $command, ?int $timeout = null): UnlockResult
    {
        if (!$command->isLocked()) {
            return UnlockResult::NotLocked;
        }

        if (null !== $timeout && !LockTimeout::isExpired($command, $timeout, $this->store->now())) {
            return UnlockResult::NotExpired;
        }

        $command->setLocked(false);

        return UnlockResult::Unlocked;
    }
}
