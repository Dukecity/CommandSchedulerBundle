<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;

/**
 * The retries of a scheduled command (ScheduledCommandInterface::getRetries()): whether a failed run is retried and
 * when. The one place of this decision: ScheduledCommandLocker::release() applies it, ExecutionResult::willBeRetried()
 * reports it before (for notifications and events).
 */
final readonly class RetryPolicy
{
    /**
     * @param int $retries retries of a failed run, 0: none
     * @param int $delay   seconds between a failed run and its retry
     * @param int $count   retries made since the last run that succeeded (or used up all retries)
     */
    public function __construct(
        public int $retries,
        public int $delay,
        public int $count,
    ) {
    }

    /**
     * The policy of a command, with the retry count of its current run.
     */
    public static function of(ScheduledCommandInterface $command): self
    {
        return new self($command->getRetries(), $command->getRetryDelay(), $command->getRetryCount());
    }

    /**
     * Is a failed run retried: did it fail in a way a retry may fix (ExecutionStatus::isRetryable()), and are retries
     * left?
     */
    public function willRetry(bool $retryable): bool
    {
        return $retryable && $this->count < $this->retries;
    }

    /**
     * When the retry of a run that failed at $failedAt is due.
     */
    public function nextRetryAt(\DateTimeImmutable $failedAt): \DateTimeImmutable
    {
        return $failedAt->modify(sprintf('+%d seconds', $this->delay));
    }
}
