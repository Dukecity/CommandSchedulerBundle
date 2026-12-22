<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;

/**
 * The result of a monitor check: the enabled commands that failed on their last execution, whose lock timed out or
 * whose cron expression is invalid (they would never run).
 */
final readonly class MonitorReport implements \Countable
{
    /**
     * @param list<ScheduledCommandInterface> $failedCommands
     */
    public function __construct(
        public array $failedCommands,
        public \DateTimeImmutable $checkedAt,
    ) {
    }

    public function isHealthy(): bool
    {
        return [] === $this->failedCommands;
    }

    public function count(): int
    {
        return count($this->failedCommands);
    }
}
