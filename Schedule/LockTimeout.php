<?php

namespace Dukecity\CommandSchedulerBundle\Schedule;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;

/**
 * The single rule for "a locked (running) command has timed out", used by scheduler:monitor,
 * /command-scheduler/api/v2/monitor and scheduler:unlock.
 *
 * A command is locked when it starts (the last execution is set at the same time). It has timed out if it
 * is still locked more than $timeout seconds later, or if its start is unknown.
 */
final class LockTimeout
{
    /**
     * @param int|false $timeout seconds, false: locked commands never time out
     */
    public static function isExpired(ScheduledCommandInterface $command, int|false $timeout, \DateTimeInterface $now): bool
    {
        if (false === $timeout || !$command->isLocked()) {
            return false;
        }

        $lastExecution = $command->getLastExecution();

        return null === $lastExecution || $lastExecution->getTimestamp() + $timeout < $now->getTimestamp();
    }
}
