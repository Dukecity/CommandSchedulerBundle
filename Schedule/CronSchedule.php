<?php

namespace Dukecity\CommandSchedulerBundle\Schedule;

use Cron\CronExpression;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;

/**
 * The single place that decides when a scheduled command runs: scheduler:execute ("is it due?")
 * and every display of the next execution (GUI, API, scheduler:list, scheduler:monitor) use it,
 * so they always agree.
 *
 * The schedule is anchored on the last execution, or on the creation if the command never ran.
 * A run that was missed (scheduler not running, command locked) is caught up on the next scheduler:execute.
 */
final class CronSchedule
{
    /**
     * The first cron match after the anchor (last execution, else creation). It is in the past if the
     * command is overdue. null: the command has neither run nor a creation date, it is due right away.
     *
     * @throws \InvalidArgumentException if the cron expression is invalid
     */
    public static function getScheduledRunDate(ScheduledCommandInterface $command): ?\DateTimeImmutable
    {
        $cron = new CronExpression((string) $command->getCronExpression());
        $anchor = $command->getLastExecution() ?? $command->getCreatedAt();

        if (null === $anchor) {
            return null;
        }

        return \DateTimeImmutable::createFromMutable($cron->getNextRunDate($anchor));
    }

    /**
     * Must scheduler:execute run the command now?
     *
     * @throws \InvalidArgumentException if the cron expression is invalid
     */
    public static function isDue(ScheduledCommandInterface $command, \DateTimeInterface $now): bool
    {
        if ($command->isDisabled() || $command->isLocked()) {
            return false;
        }

        if ($command->isExecuteImmediately()) {
            return true;
        }

        $scheduledRunDate = self::getScheduledRunDate($command);

        return null === $scheduledRunDate || $scheduledRunDate <= $now;
    }

    /**
     * When will the command run next? Overdue commands run on the next scheduler:execute: $now.
     *
     * @param bool $checkExecuteImmediately false: ignore the "execute immediately" flag
     *
     * @return \DateTimeImmutable|null null if the command is disabled or locked (running)
     *
     * @throws \InvalidArgumentException if the cron expression is invalid
     */
    public static function getNextRunDate(
        ScheduledCommandInterface $command,
        \DateTimeInterface $now,
        bool $checkExecuteImmediately = true,
    ): ?\DateTimeImmutable {
        if ($command->isDisabled() || $command->isLocked()) {
            return null;
        }

        $now = \DateTimeImmutable::createFromInterface($now);

        if ($checkExecuteImmediately && $command->isExecuteImmediately()) {
            return $now;
        }

        $scheduledRunDate = self::getScheduledRunDate($command);

        return null === $scheduledRunDate || $scheduledRunDate < $now ? $now : $scheduledRunDate;
    }
}
