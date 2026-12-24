<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Dukecity\CommandSchedulerBundle\Schedule\LockTimeout;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;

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
    private bool $releasing = false;

    public function __construct(
        private readonly ScheduledCommandStore $store,
        ?LoggerInterface $logger = null,
        private readonly ClockInterface $clock = new NativeClock(),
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
        $result = $this->tryAcquire($command);

        return $result instanceof ScheduledCommandInterface ? $result : null;
    }

    /**
     * Like acquire(), and tells why the command was not locked.
     *
     * @param bool $onlyIfDue check the current row: lock it only if it is still due (CronSchedule::isDue()). The
     *                        command may have been disabled, rescheduled or run by another scheduler since it was
     *                        selected (scheduler:execute runs the due commands one after the other).
     *
     * @return ScheduledCommandInterface|ExecutionStatus the locked, managed command; ExecutionStatus::Locked if it is
     *                                                   locked by another process (or could not be locked),
     *                                                   ExecutionStatus::Skipped if it was removed or is no longer due
     */
    public function tryAcquire(ScheduledCommandInterface $command, bool $onlyIfDue = false): ScheduledCommandInterface|ExecutionStatus
    {
        $connection = $this->store->getEntityManager()->getConnection();
        $connection->beginTransaction();

        try {
            // http://dev.mysql.com/doc/refman/5.7/en/innodb-locking-reads.html
            $currentCommand = $this->store->findForUpdate($command);
            $now = $this->clock->now();

            if (null === $currentCommand || $currentCommand->isLocked() || ($onlyIfDue && !$this->isDue($currentCommand, $now))) {
                $connection->rollBack();

                return $currentCommand?->isLocked() ? ExecutionStatus::Locked : ExecutionStatus::Skipped;
            }

            $currentCommand->setLastExecution($now);
            $currentCommand->setLocked(true);
            // cleared when the run starts, not when it ends: "execute immediately" requested during the run (GUI,
            // scheduler:execute-immediately) is kept and runs the command once more
            $currentCommand->setExecuteImmediately(false);
            // this run is the retry (or a regular run before it): release() schedules the next one if it fails
            $currentCommand->setRetryAt(null);
            $this->store->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->logger->error('ScheduledCommand could not be locked', [
                'name' => $command->getName(),
                'message' => $e->getMessage(),
            ]);

            return ExecutionStatus::Locked;
        }

        return $currentCommand;
    }

    /**
     * An invalid cron expression is never due (see CronSchedule::getScheduledRunDate()).
     */
    private function isDue(ScheduledCommandInterface $command, \DateTimeInterface $now): bool
    {
        try {
            return CronSchedule::isDue($command, $now);
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * End an execution: store the return code and unlock the command ("execute immediately" was reset by tryAcquire()).
     * The command is reloaded: the executed command may have cleared or reset the entity manager.
     *
     * @param bool $retryable the run failed in a way a retry may fix (see ExecutionStatus::isRetryable()): schedule a
     *                        retry if the command has retries left
     */
    public function release(int $id, int $returnCode, bool $retryable = false): void
    {
        $command = $this->store->find($id);

        if (null === $command) {
            // removed while it was running (e.g. by the executed command itself)
            $this->logger->notice('ScheduledCommand removed during its execution', ['id' => $id]);

            return;
        }

        $command->setLastReturnCode($returnCode);
        $command->setLocked(false);

        if ($retryable && $command->getRetryCount() < $command->getRetries()) {
            $command->setRetryCount($command->getRetryCount() + 1);
            $command->setRetryAt($this->clock->now()->modify(sprintf('+%d seconds', $command->getRetryDelay())));
            $this->logger->notice('ScheduledCommand failed, retry scheduled', [
                'name' => $command->getName(),
                'retry' => $command->getRetryCount(),
                'retries' => $command->getRetries(),
                'retry_at' => $command->getRetryAt()?->format(\DateTimeInterface::ATOM),
            ]);
        } else {
            // succeeded, not retryable or no retries left: the next failure starts over
            $command->setRetryCount(0);
            $command->setRetryAt(null);
        }

        $this->releasing = true;
        try {
            $this->store->flush();
        } finally {
            $this->releasing = false;
        }
    }

    /**
     * Is release() storing the end of an execution right now? Otherwise a command is unlocked manually (audit log).
     */
    public function isReleasing(): bool
    {
        return $this->releasing;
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

        if (null !== $timeout && !LockTimeout::isExpired($command, $timeout, $this->clock->now())) {
            return UnlockResult::NotExpired;
        }

        $command->setLocked(false);

        return UnlockResult::Unlocked;
    }
}
