<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;

/**
 * Why a command is in a MonitorReport (scheduler:monitor, the monitor endpoints, the notification).
 */
enum MonitorReason: string
{
    /** The last execution failed (return code other than 0). */
    case Failed = 'failed';

    /** Locked (running) for longer than the option "lock_timeout". */
    case LockTimeout = 'lock_timeout';

    /** The cron expression is invalid or never matches a date: the command would never run. */
    case InvalidSchedule = 'invalid_schedule';

    /**
     * The reason of a command reported by SchedulerMonitor::check(). A command that is both failed and invalid is
     * reported as invalid: it will not run again until its schedule is fixed.
     */
    public static function of(ScheduledCommandInterface $command): self
    {
        return match (true) {
            $command->isLocked() => self::LockTimeout,
            !CronSchedule::isValid($command->getCronExpression()) => self::InvalidSchedule,
            default => self::Failed,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Failed => 'failed',
            self::LockTimeout => 'lock timed out',
            self::InvalidSchedule => 'invalid schedule',
        };
    }

    /**
     * One line for plain text reports (mail, log): "name: reason, return code ..., last execution ...".
     */
    public static function describe(ScheduledCommandInterface $command): string
    {
        return sprintf(
            '%s: %s, last return code: %s, last execution: %s',
            $command->getName(),
            self::of($command)->label(),
            $command->getLastReturnCode() ?? 'none',
            $command->getLastExecution()?->format('Y-m-d H:i') ?? 'never'
        );
    }
}
