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

    /** Locked (running) for longer than the option "lock_timeout" (one day without it). */
    case LockTimeout = 'lock_timeout';

    /** The cron expression is invalid or never matches a date: the command would never run. */
    case InvalidSchedule = 'invalid_schedule';

    /**
     * A guess from the state of the command alone, for reports without reasons (MonitorReport::reasonOf() and
     * SchedulerCommandFailedEvent::getReason() know the actual reason). Whether a lock timed out can't be told
     * without the timeout: a locked command whose last run failed may simply be running, it counts as failed.
     */
    public static function of(ScheduledCommandInterface $command): self
    {
        return match (true) {
            !CronSchedule::isValid($command->getCronExpression()) => self::InvalidSchedule,
            0 !== ($command->getLastReturnCode() ?? 0) => self::Failed,
            $command->isLocked() => self::LockTimeout,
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
     *
     * @param self|null $reason null: guessed, see of()
     */
    public static function describe(ScheduledCommandInterface $command, ?self $reason = null): string
    {
        return sprintf(
            '%s: %s, last return code: %s, last execution: %s',
            $command->getName(),
            ($reason ?? self::of($command))->label(),
            $command->getLastReturnCode() ?? 'none',
            $command->getLastExecution()?->format('Y-m-d H:i') ?? 'never'
        );
    }
}
