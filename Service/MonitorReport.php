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
     * @param array<int, MonitorReason>       $reasons        why each command is reported, by command id
     */
    public function __construct(
        public array $failedCommands,
        public \DateTimeImmutable $checkedAt,
        public array $reasons = [],
    ) {
    }

    /**
     * Why the command is reported (falls back to a guess, see MonitorReason::of()).
     */
    public function reasonOf(ScheduledCommandInterface $command): MonitorReason
    {
        return $this->reasons[$command->getId() ?? -1] ?? MonitorReason::of($command);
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
