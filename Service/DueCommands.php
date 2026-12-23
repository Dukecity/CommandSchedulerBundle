<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

/**
 * The scheduled commands scheduler:execute runs now: enabled, not locked and due (see CronSchedule::isDue()).
 */
final readonly class DueCommands
{
    public function __construct(
        private ScheduledCommandStore $store,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * Ordered by priority (highest first). Commands with an invalid cron expression are skipped.
     *
     * @return list<ScheduledCommandInterface>
     */
    public function find(): array
    {
        $now = $this->clock->now();

        return array_values(array_filter(
            $this->store->findEnabledCommand(),
            static function (ScheduledCommandInterface $command) use ($now): bool {
                try {
                    return CronSchedule::isDue($command, $now);
                } catch (\InvalidArgumentException) {
                    return false;
                }
            }
        ));
    }
}
