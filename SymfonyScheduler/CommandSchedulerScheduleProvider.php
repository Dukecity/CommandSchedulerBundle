<?php

namespace Dukecity\CommandSchedulerBundle\SymfonyScheduler;

use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Option "symfony_scheduler": a Symfony Scheduler schedule that replaces the cron job (or scheduler:start) running
 * scheduler:execute. Run it with "bin/console messenger:consume scheduler_<name>" (name: option
 * "symfony_scheduler.name", default "command_scheduler").
 *
 * The schedule has a single message every minute, not one message per scheduled command: the commands are read from
 * the database on every run (DueCommands), so commands added, changed or disabled in the GUI apply without
 * restarting the worker, and runs missed while no worker was running are caught up.
 *
 * Options like "stateful" or "lock_factory" are set in the configuration of the scheduler: scheduler.schedules.<name>
 * (several workers then generate the message only once; without, the row locks of the scheduled commands still
 * prevent parallel executions).
 */
final readonly class CommandSchedulerScheduleProvider implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return new Schedule()->add(RecurringMessage::cron('* * * * *', new RunDueCommandsMessage()));
    }
}
